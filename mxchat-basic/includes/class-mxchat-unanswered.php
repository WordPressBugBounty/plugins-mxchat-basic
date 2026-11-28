<?php
/**
 * Unanswered questions: the "Unanswered" section of the Transcripts screen (plan 5ea6e4).
 *
 * Lists what visitors asked that the chatbot found nothing for, and chats they rated down, and
 * lets an administrator write the answer into the knowledge base from the list. Everything is
 * read from rows the chat already stores; nothing here runs during a chat and no AI is called
 * to build the list.
 *
 * What is stored, and what it can and cannot tell
 *   Transcript rows carry a role (user, bot, agent, system), the text, the signed-in user and a
 *   time. The AI's own reply row also carries rag_context, a JSON record of the knowledge lookup:
 *     - 3.2.20 and later: written whenever a lookup ran, with top_matches empty when nothing came
 *       back. Earlier versions wrote it only when top_matches had something in it (or Actions were
 *       scored), and their streamed replies have no sources_used / total_chunks_used.
 *     - WordPress database: the ten closest entries, each with similarity, above_threshold,
 *       used_for_context and whether the visitor's role may see it. sources_used does not count
 *       manual entries, so a reply built on manual entries alone reads sources_used 0.
 *     - Pinecone (both index kinds): the same fields for the first ten results. A failed request
 *       and an empty namespace look the same: no matches.
 *     - OpenAI Vector Store: only what the store returned, always flagged used; no threshold, no
 *       counts. "Nothing found" also covers a failed request and a search the model skipped.
 *   Rows of an Action, a form, a live agent or an add-on carry no rag_context, so nothing can be
 *   said about them. Uploads and removals of a visitor's own document are rows marked in the model
 *   column (3.2.30). Not recorded anywhere: which bot answered (except through bot_id in
 *   rag_context, when present, or the rating of the chat), and whether a reply came from the AI
 *   instructions or the page the visitor was on.
 *   A rating is one per conversation, never per reply.
 *
 * The index
 *   Working the rule out for every reply on every page load would read the whole rag_context
 *   column, so verdicts are kept in one non-autoloaded option as row ids, times and a hash: no
 *   text, no identity. Rows are read in primary-key order in small steps, newest first, and a
 *   later visit reads only rows added since. Question text always comes from the transcript row
 *   itself, so deleting a chat (by hand, by retention or by a privacy erasure) removes its
 *   questions here at once.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MxChat_Unanswered {

    /** Answered and dismissed questions: hash => time, positive answered, negative dismissed. */
    const STATE_OPTION = 'mxchat_unanswered_state';

    /** The derived index described above. Safe to delete: it is built again. */
    const INDEX_OPTION = 'mxchat_unanswered_index';

    /** Raise when the rule or the line format changes, so every site builds its index again. */
    const RULE_VERSION = 2;

    const NONCE_VIEW  = 'mxchat_unanswered_view';
    const NONCE_WRITE = 'mxchat_unanswered_write';

    /** Transcript rows read per step. */
    const BATCH_ROWS = 400;

    /** Occurrences kept; the oldest go first. */
    const MAX_ITEMS = 5000;

    /** Remembered answered / dismissed questions; the oldest go first. */
    const MAX_STATE = 3000;

    const PER_PAGE = 20;

    /** The model column of a row about a visitor's own document (MxChat_Chat_Documents::ROW_MODEL). */
    const DOCUMENT_ROW = 'mxchat:chat-document';

    /** Seconds a visitor's uploaded document can still be answering their questions. */
    const DOCUMENT_TIME = 3600;

    /** A very short message is listed once visitors in this many chats have sent it. */
    const SHORT_MIN_CHATS = 3;

    /** Milliseconds a request may spend reading new rows (one step always runs). */
    const BUDGET_LIST  = 120;
    const BUDGET_LIGHT = 150;
    const BUDGET_SCAN  = 1200;

    public static function init() {
        add_action('wp_ajax_mxchat_unanswered_list', array(__CLASS__, 'ajax_list'));
        add_action('wp_ajax_mxchat_unanswered_scan', array(__CLASS__, 'ajax_scan'));
        add_action('wp_ajax_mxchat_unanswered_answer', array(__CLASS__, 'ajax_answer'));
        add_action('wp_ajax_mxchat_unanswered_set', array(__CLASS__, 'ajax_set'));
    }

    // =====================================================================
    // The rule (pure: no database, no WordPress calls)
    // =====================================================================

    /**
     * Could the chatbot not answer this turn?
     *
     * Examples (question / reply record => result):
     *   "Do you ship to Norway?"  best match 28%, 35% needed           => listed, no_match (below)
     *   "Do you ship to Norway?"  a match with used_for_context true   => not listed
     *   "Do you ship to Norway?"  sources_used 0, total_chunks_used 2  => not listed (manual entries)
     *   "Do you ship to Norway?"  top_matches empty                    => listed, no_match (empty)
     *   "What do members pay?"    62% match the visitor may not see    => listed, no_match (restricted)
     *   "Where is my order?"      tool_calls with ok true              => not listed (a tool answered)
     *   "Where is my order?"      tool_calls all failed, no match      => listed, no_match, tool_failed
     *   "Sign me up"              action_analysis with triggered true  => not listed (an Action answered)
     *   "Do you ship to Norway?"  no rag_context, or no top_matches    => not listed (cannot tell)
     *   "hello" / "Danke schön" / "ok thank you very much"             => kind talk, not listed
     *   "How are you?" (a whole courtesy phrase) / "Hello?"            => kind talk, not listed
     *   "Is this good for my team?"                                    => a question like any other
     *   "refund policy"           nothing used                         => kind short, listed from 3 chats
     *   "me@example.com" / "12345" / an image or wizard turn           => kind skip, never listed
     *   "That was no help"        visitor rated the chat down          => listed, rated_down
     *   "What does clause 4 say?" a document was uploaded just before  => not listed (the document may
     *                                                                     have answered), unless rated down
     *   anything by an administrator, or that a live agent took        => not listed
     *
     * What it gets wrong, by design rather than by accident:
     *   - A reply that came from the AI instructions or the page text counts as "nothing found": the
     *     data does not say. Before 3.2.30 the same goes for an uploaded document.
     *   - Small talk that reads like a question and is not in the courtesy list ("do you like
     *     football?") is listed. Dismissing it once removes it for good.
     *   - A real one- or two-word request stays hidden until three chats have sent it.
     *
     * @param array $turn question (text as stored), reply_rag (raw rag_context of the reply or null),
     *                    rated_down (bool), prev_bot (end of the bot message before it), prev_kind
     *                    (kind of the visitor message before it), by_staff (bool), live_agent (bool),
     *                    document (bool: the visitor's own document was in the chat).
     * @return array listed (bool: on its own, before grouping), kind (question|short|talk|skip),
     *               reasons (no_match, rated_down), reply (see judge_reply()).
     */
    public static function could_not_answer(array $turn) {
        $out = array('listed' => false, 'kind' => 'skip', 'reasons' => array(), 'reply' => self::judge_reply(null));

        if (!empty($turn['by_staff']) || !empty($turn['live_agent'])) {
            return $out;
        }

        $out['kind'] = self::question_kind(
            isset($turn['question']) ? $turn['question'] : '',
            isset($turn['prev_bot']) ? $turn['prev_bot'] : '',
            isset($turn['prev_kind']) ? $turn['prev_kind'] : ''
        );
        if ($out['kind'] === 'skip') {
            return $out;
        }

        $out['reply'] = self::judge_reply(isset($turn['reply_rag']) ? $turn['reply_rag'] : null);
        if ($out['reply']['state'] === 'missed' && empty($turn['document'])) {
            $out['reasons'][] = 'no_match';
        }
        if (!empty($turn['rated_down'])) {
            $out['reasons'][] = 'rated_down';
            // A visitor bothered to rate it: a short request counts like any other question.
            if ($out['kind'] === 'short') {
                $out['kind'] = 'question';
            }
        }
        $out['listed'] = !empty($out['reasons']) && $out['kind'] === 'question';

        return $out;
    }

    /**
     * What one stored rag_context says about its reply.
     *
     * @param string|array|null $rag
     * @return array state: used (knowledge went into it), handled (a tool or an Action answered),
     *               missed (the lookup ran and nothing was used), unknown (nothing recorded).
     *               For missed: why (below|restricted|empty), best, need, source, preview, role,
     *               tool_failed. Always: store, bot.
     */
    public static function judge_reply($rag) {
        $out = array(
            'state'       => 'unknown',
            'why'         => '',
            'best'        => null,
            'need'        => null,
            'source'      => '',
            'preview'     => '',
            'role'        => '',
            'store'       => '',
            'bot'         => '',
            'tool_failed' => false,
        );
        if (is_string($rag)) {
            $rag = $rag === '' ? null : json_decode($rag, true);
        }
        if (!is_array($rag)) {
            return $out;
        }

        if (isset($rag['knowledge_base_type']) && is_string($rag['knowledge_base_type'])) {
            $out['store'] = $rag['knowledge_base_type'];
        }
        if (isset($rag['bot_id']) && is_string($rag['bot_id'])) {
            $out['bot'] = $rag['bot_id'];
        }

        $matches = (isset($rag['top_matches']) && is_array($rag['top_matches'])) ? $rag['top_matches'] : null;

        $used = false;
        foreach (array('sources_used', 'total_chunks_used') as $count_key) {
            if (isset($rag[$count_key]) && is_numeric($rag[$count_key]) && (int) $rag[$count_key] > 0) {
                $used = true;
            }
        }
        if ($matches !== null) {
            foreach ($matches as $match) {
                if (is_array($match) && !empty($match['used_for_context'])) {
                    $used = true;
                    break;
                }
            }
        }
        if ($used) {
            $out['state'] = 'used';
            return $out;
        }

        $tool_worked = false;
        if (!empty($rag['tool_calls']) && is_array($rag['tool_calls'])) {
            foreach ($rag['tool_calls'] as $call) {
                if (!is_array($call)) {
                    continue;
                }
                if (!empty($call['ok'])) {
                    $tool_worked = true;
                } else {
                    $out['tool_failed'] = true;
                }
            }
        }
        $action_ran = false;
        if (!empty($rag['action_analysis']) && is_array($rag['action_analysis'])) {
            foreach ($rag['action_analysis'] as $action) {
                if (is_array($action) && !empty($action['triggered'])) {
                    $action_ran = true;
                    break;
                }
            }
        }
        if ($tool_worked || $action_ran) {
            $out['state'] = 'handled';
            return $out;
        }

        // Only Action scores or a failed tool were recorded: whether the knowledge base was
        // searched is not known (older rows, or a lookup that never started).
        if ($matches === null) {
            return $out;
        }

        $out['state'] = 'missed';
        if (isset($rag['similarity_threshold']) && is_numeric($rag['similarity_threshold']) && (float) $rag['similarity_threshold'] > 0) {
            $out['need'] = (float) $rag['similarity_threshold'];
        }

        $closest    = null;
        $restricted = null;
        foreach ($matches as $match) {
            if (!is_array($match) || !isset($match['similarity']) || !is_numeric($match['similarity'])) {
                continue;
            }
            $hidden = !empty($match['filtered_out']) || (isset($match['has_access']) && $match['has_access'] === false);
            if ($hidden && !empty($match['above_threshold'])) {
                if ($restricted === null || $match['similarity'] > $restricted['similarity']) {
                    $restricted = $match;
                }
            } elseif ($closest === null || $match['similarity'] > $closest['similarity']) {
                $closest = $match;
            }
        }

        $shown = $closest;
        $out['why'] = 'below';
        if ($restricted !== null) {
            $shown = $restricted;
            $out['why'] = 'restricted';
            $out['role'] = (isset($restricted['role_restriction']) && is_string($restricted['role_restriction'])) ? $restricted['role_restriction'] : '';
        } elseif ($closest === null) {
            $out['why'] = 'empty';
        }
        if ($shown !== null) {
            $out['best']    = (float) $shown['similarity'];
            $out['source']  = (isset($shown['source_display']) && is_string($shown['source_display'])) ? $shown['source_display'] : '';
            $out['preview'] = (isset($shown['content_preview']) && is_string($shown['content_preview'])) ? $shown['content_preview'] : '';
        }

        return $out;
    }

    /**
     * Is a visitor message something an owner could answer?
     *
     * Works on the shape of the message (question marks of any script, how many words, what came
     * before it) and, for messages made of courtesy words, on a list covering about thirty
     * languages. No AI call.
     *
     * @param string $raw       The message as stored.
     * @param string $prev_bot  The end of the bot message before it, '' when there is none.
     * @param string $prev_kind The kind of the visitor message before it, '' when there is none.
     * @return string question, short (too short to tell), talk (courtesy) or skip (not a question).
     */
    public static function question_kind($raw, $prev_bot = '', $prev_kind = '') {
        $text = self::plain_text($raw);
        if ($text === '' || preg_match('/\[\d+ image\(s\)\]$/', $text)) {
            return 'skip';
        }
        foreach (self::skip_prefixes() as $prefix) {
            if ($prefix !== '' && strpos($text, $prefix) === 0) {
                return 'skip';
            }
        }

        $has_email = (bool) preg_match('/[^\s@]+@[^\s@]+\.\p{L}{2,}/u', $text);
        $bare = preg_replace('/[^\s@]+@[^\s@]+\.\p{L}{2,}/u', ' ', $text);
        $bare = preg_replace('#\b(?:https?://|www\.)\S+#iu', ' ', (string) $bare);
        $bare = trim((string) $bare);
        if (!preg_match('/\p{L}/u', $bare)) {
            return 'skip'; // numbers, emoji, a lone link or address
        }

        $asks = self::asks($bare);
        if ($has_email && !$asks) {
            return 'skip'; // contact details
        }

        $courtesy = self::courtesy_profile(self::normalise($bare));
        if ($courtesy['phrase']) {
            return 'talk';
        }
        if ($courtesy['hit'] && ($asks ? $courtesy['other'] === 0 : $courtesy['left'] === 0)) {
            // Asked with a question mark, only a bare greeting or thanks is talk ("Hello?"). Courtesy
            // words alone do not make it so: "Is this good for my team?" asks something.
            return 'talk';
        }
        if ($courtesy['thanks'] && !$asks && $courtesy['left'] <= 3) {
            return 'short'; // "thanks that was very helpful"
        }

        $words = $courtesy['words']; // greeting words are not counted: "hi, refund policy" is two
        if ($asks) {
            if ($words >= 2) {
                return 'question';
            }
            // One word: "Versandkosten?" asks something, "what?" does not.
            return self::length(self::normalise($bare)) >= 8 ? 'question' : 'short';
        }

        $bot_asked = self::asks_at_end(self::plain_text($prev_bot));
        if ($bot_asked && $courtesy['first_affirm'] && $words <= 8) {
            return 'talk'; // "yes the blue one please", answering the chatbot
        }
        if ($bot_asked && $prev_kind === 'question' && $words <= 4) {
            return 'short'; // probably an answer to the chatbot's own question
        }

        return $words >= 3 ? 'question' : 'short';
    }

    /**
     * Whether a group of the same question is listed: any occurrence reads as a question, or it is
     * a short message that visitors in SHORT_MIN_CHATS chats have sent.
     *
     * @param array $kinds Kind letters seen: q, s, t.
     * @param int   $chats Chats it was asked in.
     */
    public static function group_is_listed(array $kinds, $chats) {
        if (isset($kinds['q'])) {
            return true;
        }
        return isset($kinds['s']) && $chats >= self::SHORT_MIN_CHATS;
    }

    /** Visitor text as a person reads it: no slashes, tags, entities or hidden characters. */
    public static function plain_text($raw) {
        $text = stripslashes((string) $raw);
        if (!preg_match('//u', $text)) {
            $text = (string) preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', ' ', $text);
        }
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#isu', ' ', $text);
        $text = preg_replace('#<(?:br|/p|/div|/li)\b[^>]*>#iu', ' ', (string) $text);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8');
        // Zero-width and text-direction controls: invisible, and able to disguise what is shown.
        $text = preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text);
        $text = preg_replace('/[\p{Z}\p{C}]+/u', ' ', (string) $text);
        return trim((string) $text);
    }

    /** Longest question the answer panel starts from. */
    const SUGGESTED_LENGTH = 200;

    /**
     * The visitor's words as a starting point for the question that is saved with an answer. What is
     * saved becomes knowledge the chatbot relies on, so the words come without web, mail and other
     * addresses (with or without a scheme) and short enough to be read at a glance; the panel shows
     * the original beside it.
     *
     * A sentence that runs on without a space ("late.When") is kept, with the space put in, so it is
     * no address either. Anything else that looks like one goes: better a word too many taken out of
     * a suggestion than a stranger's link left in.
     */
    public static function suggested_question($raw) {
        $text = self::plain_text($raw);
        // Six times the longest suggestion is plenty to work from, and bounds the work.
        if (preg_match('/^.{0,1200}/us', $text, $part)) {
            $text = $part[0];
        }
        // Browsers read full-width letters as plain ones and the ideographic full stops as dots.
        $text = preg_replace_callback('/[\x{FF10}-\x{FF19}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}]/u', array(__CLASS__, 'plain_letter'), $text);
        $text = preg_replace('/(?<=[a-z0-9])[\x{3002}\x{FF0E}\x{FF61}](?=[a-z0-9])/iu', '.', (string) $text);
        // scheme://..., and the schemes that do without the slashes
        $text = preg_replace('#[\p{L}][\p{L}\p{N}+.\-]{0,30}:\s?/{2,}\S*#iu', ' ', (string) $text);
        $text = preg_replace('#\b(?:mailto|tel|sms|javascript|vbscript|data|blob|file|skype|whatsapp|callto):\S*#iu', ' ', (string) $text);
        // //host, and mail addresses with what hangs on them
        $text = preg_replace('#(?<![\p{L}\p{N}])/{2,}\S+#u', ' ', (string) $text);
        $text = preg_replace('/[^\s@]{0,64}@\S+/u', ' ', (string) $text);
        // 192.0.2.1, [2001:db8::1]
        $text = preg_replace('#(?<![\p{N}.])\d{1,3}(?:\.\d{1,3}){3,}\.?(?::\d{1,5})?(?:[/?\#]\S*)?#u', ' ', (string) $text);
        $text = preg_replace('#\[[0-9a-f:.]*:[0-9a-f:.]*\](?::\d{1,5})?(?:[/?\#]\S*)?#iu', ' ', (string) $text);
        // name.name..., whatever the case and the script, then plain letters alone once more: a name
        // glued to a run of another script is still found
        $path = '(?::\d{2,5})?(?:[/\#]\S*|\?(?=[\p{L}\p{N}])\S*)?';
        $text = preg_replace_callback(
            '#(?<![\p{L}\p{N}_])(?:[\p{L}\p{N}][\p{L}\p{N}_\-]*\.)+(?:xn--[a-z0-9\-]{2,59}|[a-z]{2,24}(?![a-z0-9\-])|\p{L}{2,24}(?!\p{L}))' . $path . '#iu',
            array(__CLASS__, 'without_address'),
            (string) $text
        );
        $text = preg_replace_callback(
            '#(?<![a-z0-9_\-])(?:[a-z0-9][a-z0-9_\-]*\.)+(?:xn--[a-z0-9\-]{2,59}|[a-z]{2,24})(?![a-z0-9\-])' . $path . '#iu',
            array(__CLASS__, 'without_address'),
            (string) $text
        );
        $text = preg_replace('/\s+([,.;:!?\x{3002}\x{FF01}\x{FF1F}\x{061F}])/u', '$1', (string) $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t,;:");

        if (self::length($text) > self::SUGGESTED_LENGTH) {
            preg_match('/^.{0,' . self::SUGGESTED_LENGTH . '}/us', $text, $part);
            // Back to the last space, unless the text has none.
            $cut = preg_replace('/\s+\S*$/u', '', $part[0]);
            $text = ($cut !== '' && $cut !== null) ? $cut : $part[0];
        }
        return rtrim($text);
    }

    /** A full-width letter or digit as the plain one. */
    private static function plain_letter($match) {
        $code = ord($match[0][2]) - 0x80 + (ord($match[0][1]) === 0xBC ? 0xFF00 : 0xFF40);
        return chr($code - 0xFEE0);
    }

    /** One name.name found by suggested_question(): '' when it is an address, else the words with a space. */
    private static function without_address($match) {
        $found = $match[0];
        $labels = explode('.', $found);
        if (count($labels) === 2 && preg_match('/^\p{L}+$/u', $labels[1])) {
            $last = self::lower($labels[1]);
            if (in_array($last, array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'jpg', 'jpeg', 'png'), true)) {
                return $found; // a file somebody asks about
            }
            // "late.When": a capital after the dot, and not one of the usual endings.
            $endings = ' com net org info biz shop store online site website app dev page link click live club top xyz vip win pro tech cloud space world today media news blog email support help chat group team bank money loan cash pay finance casino bet game games hotel travel food art design studio agency digital global center company business services solutions market sale deals discount promo free best gift health doctor clinic dental law legal edu gov mil int mobi name tel jobs museum coop aero asia cat travel zone red blue green black pink ';
            if (preg_match('/^\p{Lu}\p{Ll}{2,}$/u', $labels[1]) && strpos($endings, ' ' . $last . ' ') === false) {
                return $labels[0] . '. ' . $labels[1];
            }
        }
        return ' ';
    }

    /** Text reduced to its words: lower case, no punctuation, at most 300 characters. */
    public static function normalise($raw) {
        $text = self::lower(self::plain_text($raw));
        $text = preg_replace('/[\'\x{2018}\x{2019}\x{02BC}\x{0060}\x{00B4}]/u', '', $text);
        $text = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', (string) $text));
        if (preg_match('/^.{0,300}/us', $text, $cut)) {
            $text = trim($cut[0]);
        }
        return $text;
    }

    /**
     * The key one question is grouped and remembered under: a hash of its words and the bot.
     * "Do you ship to Norway?" and "do you ship to norway" are the same question.
     */
    public static function group_key($raw, $bot) {
        return substr(md5((string) $bot . "\n" . self::normalise($raw)), 0, 16);
    }

    /**
     * Groups index lines into questions.
     *
     * @param array $items      Lines as parse_items() returns them.
     * @param array $state      hash => time, positive answered, negative dismissed.
     * @param int   $since      Occurrences before this time do not count (0 = all).
     * @param bool  $with_short Include short messages and courtesy.
     * @return array Groups, newest first.
     */
    public static function group_items(array $items, array $state, $since, $with_short) {
        $groups = array();
        foreach ($items as $item) {
            $key = $item['k'];
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'key' => $key, 't' => 0, 'u' => 0, 'b' => 0, 'score' => 0, 'n' => 0, 'bot' => $item['o'],
                    'chats' => array(), 'every_chat' => array(), 'kinds' => array(), 'reasons' => array(),
                );
            }
            $g = &$groups[$key];
            // Whether a short message is worth listing is judged on the whole window.
            $g['every_chat'][$item['s']] = true;
            $g['kinds'][$item['q']] = true;
            if ($item['t'] >= $since) {
                $g['chats'][$item['s']] = true;
                $g['n']++;
                $g['reasons'][$item['r']] = true;
                if ($item['t'] >= $g['t']) {
                    $g['t'] = $item['t'];
                    $g['u'] = $item['u'];
                }
                // The reply to explain: the newest one that found nothing, else the newest rated one.
                $score = $item['t'] + ($item['r'] === 'n' ? 1e11 : 0);
                if ($item['b'] > 0 && $score >= $g['score']) {
                    $g['b'] = $item['b'];
                    $g['score'] = $score;
                }
            }
            unset($g);
        }

        $out = array();
        foreach ($groups as $key => $group) {
            if ($group['n'] === 0) {
                continue;
            }
            $listed = self::group_is_listed($group['kinds'], count($group['every_chat']));
            if (!$listed && !$with_short) {
                continue;
            }
            $mark = isset($state[$key]) ? (int) $state[$key] : 0;
            $group['mark']   = abs($mark);
            $group['again']  = false;
            $group['status'] = 'open';
            if ($mark < 0) {
                $group['status'] = 'dismissed';
            } elseif ($mark > 0 && $group['t'] <= $mark) {
                $group['status'] = 'answered';
            } elseif ($mark > 0) {
                $group['again'] = true; // answered before, and a visitor still got nothing
            }
            $group['short'] = !$listed;
            $group['chats'] = count($group['chats']);
            unset($group['every_chat'], $group['score']);
            $out[] = $group;
        }
        usort($out, array(__CLASS__, 'newest_first'));

        return $out;
    }

    /** Index lines, one per occurrence: reply row, question row, time, key, chat, kind, reason, bot. */
    public static function pack_items(array $items) {
        $lines = array();
        foreach ($items as $i) {
            $lines[] = $i['b'] . ',' . $i['u'] . ',' . $i['t'] . ',' . $i['k'] . ',' . $i['s'] . ',' . $i['q'] . ',' . $i['r'] . ',' . $i['o'];
        }
        return implode("\n", $lines);
    }

    public static function parse_items($packed) {
        $items = array();
        if (!is_string($packed) || $packed === '') {
            return $items;
        }
        foreach (explode("\n", $packed) as $line) {
            $p = explode(',', $line);
            if (count($p) !== 8 || strlen($p[3]) !== 16 || strspn($p[3], '0123456789abcdef') !== 16) {
                continue;
            }
            $items[] = array(
                'b' => (int) $p[0], 'u' => (int) $p[1], 't' => (int) $p[2], 'k' => $p[3],
                's' => $p[4], 'q' => $p[5], 'r' => $p[6], 'o' => $p[7],
            );
        }
        return $items;
    }

    private static function newest_first($a, $b) {
        if ($a['t'] === $b['t']) {
            return $b['u'] - $a['u'];
        }
        return ($a['t'] < $b['t']) ? 1 : -1;
    }

    private static function lower($text) {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    private static function length($text) {
        return (int) preg_match_all('/./us', $text);
    }

    /** A question mark in any script. Greek uses the semicolon. */
    private static function asks($text) {
        if (preg_match('/[?\x{00BF}\x{037E}\x{055E}\x{061F}\x{1367}\x{2047}-\x{2049}\x{2E2E}\x{A60F}\x{FF1F}]/u', $text)) {
            return true;
        }
        return (bool) preg_match('/\p{Greek}[^;]*;\s*$/u', $text);
    }

    /** Whether a message ends by asking something (an emoji, quote or bracket may follow the mark). */
    private static function asks_at_end($text) {
        if ($text === '') {
            return false;
        }
        if (preg_match('/[?\x{061F}\x{055E}\x{1367}\x{FF1F}][\s"\'\x{201D}\x{2019})\]*_\p{S}\x{FE0F}]*$/u', $text)) {
            return true;
        }
        return (bool) preg_match('/\p{Greek}[^;.!]*;\s*$/u', $text);
    }

    /**
     * Words in a text. Scripts written without spaces count two (Han, kana) or four (Thai and
     * others) letters a word; Korean, which packs a phrase into one word, two and a half syllables.
     */
    private static function units($text) {
        $cjk  = (int) preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $text);
        $sea  = (int) preg_match_all('/[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $text);
        $kor  = (int) preg_match_all('/\p{Hangul}/u', $text);
        $rest = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Hangul}]+/u', ' ', $text);
        $words = (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u', (string) $rest);
        return $words + (int) ceil($cjk / 2) + (int) ceil($sea / 4) + (int) ceil($kor * 2 / 5);
    }

    /**
     * How much of a normalised message is courtesy.
     *
     * @return array phrase (the whole message is a known courtesy phrase), hit (has a greeting,
     *               thanks or yes/no word), thanks, first_affirm, words (words that are not
     *               greetings), other (words that are neither greeting nor thanks), left (words
     *               that are no courtesy at all).
     */
    private static function courtesy_profile($norm) {
        $lists = self::courtesy_words();
        $out = array('phrase' => false, 'hit' => false, 'thanks' => false, 'first_affirm' => false, 'words' => 0, 'other' => 0, 'left' => 0);
        if (isset($lists['phrases'][$norm])) {
            $out['phrase'] = true;
            return $out;
        }

        $text = $norm;
        $greetings = 0;
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $text)) {
            // No spaces to split on: take the known phrases out, longest first.
            foreach ($lists['joined'] as $phrase => $class) {
                $count = 0;
                $text = str_replace($phrase, ' ', $text, $count);
                if ($count > 0) {
                    $out['hit'] = true;
                    if ($class === 'greet') {
                        $greetings += $count * self::units($phrase);
                    } elseif ($class === 'thanks') {
                        $out['thanks'] = true;
                    } else {
                        $out['other'] += $count * self::units($phrase);
                        if (strpos($norm, $phrase) === 0) {
                            $out['first_affirm'] = true;
                        }
                    }
                }
            }
            if ($out['hit'] && preg_match('/^[\s' . $lists['particles'] . ']*$/u', $text)) {
                $text = '';
            }
        }

        $first = true;
        $rest = array();
        $closing = 0;
        foreach (preg_split('/ +/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $units = max(1, self::units($token));
            if (isset($lists['greet'][$token])) {
                $out['hit'] = true;
                $greetings += $units;
                $first = false;
                continue;
            }
            $rest[] = $token;
            if (isset($lists['thanks'][$token])) {
                $out['hit'] = true;
                $out['thanks'] = true;
                $first = false;
                continue;
            }
            $out['other'] += $units;
            if (isset($lists['affirm'][$token])) {
                $out['hit'] = true;
                if ($first) {
                    $out['first_affirm'] = true;
                }
            } elseif (isset($lists['closing'][$token])) {
                $closing += $units;
            } elseif (!isset($lists['filler'][$token])) {
                $out['left'] += $units;
            }
            $first = false;
        }
        if (!$out['thanks']) {
            $out['left'] += $closing; // "for your help" closes a thank-you; elsewhere these are ordinary words
        }
        $out['words'] = max(0, self::units($norm) - $greetings);
        while (count($rest) > 1 && isset($lists['polite'][end($rest)])) {
            array_pop($rest); // "can you help me please"
        }
        while ($greetings > 0 && count($rest) > 1 && isset($lists['greeted'][$rest[0]])) {
            array_shift($rest); // "hi there, how are you"
        }
        if (isset($lists['phrases'][implode(' ', $rest)])) {
            $out['phrase'] = true; // "hello, how are you"
        }

        return $out;
    }

    /**
     * Courtesy words, normalised (lower case, no punctuation), about thirty languages. A message
     * made only of these, and not asked as a question, is small talk; the closing words count only
     * beside a thank-you. Add a language with the mxchat_unanswered_courtesy_words filter: lists
     * greet, thanks, affirm, filler, closing and phrases, each word or phrase as a key.
     */
    public static function courtesy_words() {
        static $lists = null;
        if ($lists !== null) {
            return $lists;
        }

        $lists = array(
            'greet' => self::word_set(
                'hello hi hii hiii hey heya hiya howdy yo greetings helo hallo'
                . ' hola holaa buenas buenos saludos olá ola oi alô bonjour bonsoir salut coucou allo allô'
                . ' moin servus grüezi gruezi grüß gruss hallöchen guten ciao salve buongiorno buonasera buondì'
                . ' hoi dag goedemorgen goedemiddag goedenavond hej hejsan tjena hei moi terve moikka heisann'
                . ' cześć czesc witam witaj siema ahoj čau cau zdravím zdravim nazdar dobrý dobry szia sziasztok szervusz üdv helló'
                . ' bună buna zdravo bok pozdrav здравейте здравей здраво привет здравствуйте здравствуй добрый доброе привіт вітаю добридень'
                . ' γεια γειά χαίρετε καλημέρα καλησπέρα merhaba merhabalar selam selamlar günaydın'
                . ' مرحبا مرحبًا مرحباً السلام سلام عليكم أهلا اهلا أهلاً درود שלום היי הי नमस्ते नमस्कार'
                . ' halo hai selamat chào xin salamat kumusta tere sveiki labas habari jambo'
                . ' 안녕하세요 안녕 안녕하십니까 여보세요'
            ),
            'thanks' => self::word_set(
                'thanks thank thx tnx ty thankyou cheers bye goodbye cya bai'
                . ' gracias adiós adios chao chau obrigado obrigada obg valeu tchau merci revoir'
                . ' danke dankeschön dankeschoen tschüss tschüß tschuess grazie arrivederci bedankt dank dankjewel dankuwel doei'
                . ' tack hejdå takk tak farvel hejhej kiitos kiitti näkemiin'
                . ' dziękuję dziekuje dzięki dzieki pa děkuji dekuji děkuju díky diky ďakujem dakujem ďakujeme'
                . ' köszönöm koszonom köszi kösz viszlát mulțumesc multumesc mersi revedere hvala doviđenja dovidenja'
                . ' благодаря мерси спасибо благодарю пока дякую ευχαριστώ ευχαριστω αντίο'
                . ' teşekkürler tesekkurler teşekkür tesekkur sağol sagol hoşçakal'
                . ' شكرا شكرًا شكراً ممنون متشکرم مرسی תודה धन्यवाद शुक्रिया'
                . ' terima kasih makasih cảm cám ơn aitäh paldies ačiū aciu asante dankie gràcies'
                . ' 감사합니다 고맙습니다 고마워요 고마워 감사해요'
            ),
            'affirm' => self::word_set(
                'yes yeah yep yup ya yess no nope nah ok okay okey k kk sure fine great cool nice perfect awesome good right alright correct exactly super lol haha'
                . ' sí si vale claro perfecto bueno genial sim não nao certo beleza oui non daccord parfait'
                . ' ja nein genau gut klar alles va bene perfetto certo nee prima goed jo nej ikke joo kyllä ei'
                . ' tak nie dobra dobrze ano ne dobře dobre igen nem jó rendben da nu bine može moze'
                . ' да нет хорошо окей ок так ні добре ναι όχι εντάξει evet hayır hayir tamam'
                . ' نعم لا حسنا تمام بله خیر כן לא בסדר हाँ हां नहीं ठीक ya tidak baik vâng không dạ'
                . ' 네 예 아니요 아니오 좋아요 알겠습니다'
            ),
            'filler' => self::word_set(
                'you u very much so lot lots many a an there again all my friend dear please pls plz sir madam maam mam team everyone everybody guys'
                . ' morning afternoon evening day night welcome'
                . ' muchas muy mucho por favor días dias tardes noches día muito tarde noite bom boa tudo de nada'
                . ' beaucoup bien vous sil te plaît plait bonne journée soirée'
                . ' schön schoen sehr vielen dank morgen tag abend bitte lieben gruß grusse'
                . ' mille molte tante buona giornata serata prego'
                . ' u je wel heel erg alstublieft fijne avond så mycket mange hyvää päivää paljon'
                . ' bardzo dzień dobry wieczór den večer moc szépen napot kívánok köszönettel foarte mult ziua'
                . ' очень большое день утро вечер пожалуйста вам дуже щиро πολύ σας günler çok ederim iyi akşamlar'
                . ' جزيلا عليكم و وبركاته ورحمة الله रूप बहुत pagi siang sore malam banyak bạn nhiều'
                . ' 정말 너무'
            ),
            // Only beside a thank-you: "thank you for your help".
            'closing' => self::word_set(
                'for your the help helping that was have weekend time support reply answer'
                . ' tu su ayuda pela ajuda pour votre aide für die hilfe per laiuto aiuto voor hulp för hjälpen za pomoc за помощь'
            ),
            // Dropped from the end before a phrase is looked up: "can you help me please".
            'polite'  => self::word_set('please pls plz sir madam maam mam bitte'),
            // Who a greeting is to, dropped likewise: "hi there, how are you".
            'greeted' => self::word_set('there all everyone everybody team guys folks again sir madam maam'),
            'phrases' => array_fill_keys(array(
                'good morning', 'good afternoon', 'good evening', 'good day', 'good night', 'hello there', 'hi there', 'hey there', 'there',
                'have a nice day', 'have a good day', 'have a great day', 'have a nice weekend', 'have a good weekend', 'have a good one',
                'that is great', 'thats great', 'that is good', 'thats good', 'that is fine', 'thats fine', 'that is ok', 'thats ok', 'that is right', 'thats right',
                'that is correct', 'thats correct', 'its ok', 'it is ok', 'its fine', 'its all good', 'all good', 'sounds good', 'i got it',
                'thank you that is all', 'thank you thats all', 'thanks that is all', 'thanks thats all',
                'buenos días', 'buenos dias', 'buenas tardes', 'buenas noches', 'bom dia', 'boa tarde', 'boa noite', 'bonne journée', 'bonne soirée',
                'guten morgen', 'guten tag', 'guten abend', 'buona giornata', 'buona serata', 'dzień dobry', 'dobry wieczór', 'dobrý den', 'добрый день', 'доброе утро', 'добрый вечер',
                'how are you', 'how are you doing', 'how are you today', 'how are you doing today', 'how are u', 'how r u', 'hows it going', 'whats up', 'what is up', 'sup', 'how do you do',
                'hello how are you', 'hi how are you', 'hey how are you', 'are you there', 'is anyone there', 'anyone there', 'is anybody there',
                'are you a bot', 'are you a robot', 'are you human', 'are you a human', 'are you real', 'are you ai', 'are you an ai', 'is this a bot', 'is this a real person',
                'who are you', 'what are you', 'what is your name', 'whats your name', 'what can you do', 'how can you help', 'how can you help me',
                'can you help', 'can you help me', 'could you help me', 'i need help', 'need help', 'help me', 'help', 'please help', 'i have a question', 'can i ask a question', 'can i ask you a question', 'thats all', 'that is all', 'no thats all', 'nothing else', 'i see', 'got it', 'never mind', 'nevermind', 'test', 'testing', 'just testing', 'this is a test',
                'cómo estás', 'como estas', 'cómo está', 'como esta', 'qué tal', 'que tal', 'quién eres', 'quien eres', 'puedes ayudarme', 'me puedes ayudar', 'necesito ayuda', 'eres un robot', 'cómo te llamas', 'prueba',
                'tudo bem', 'como vai', 'como você está', 'quem é você', 'pode me ajudar', 'preciso de ajuda', 'teste',
                'ça va', 'ca va', 'comment ça va', 'comment ca va', 'comment allez vous', 'comment vas tu', 'qui es tu', 'qui êtes vous', 'pouvez vous maider', 'jai besoin daide', 'es tu un robot',
                'ist jemand da', 'ist da jemand', 'wie gehts', 'wie geht es dir', 'wie geht es ihnen', 'wie gehts dir', 'wer bist du', 'bist du ein bot', 'kannst du mir helfen', 'können sie mir helfen', 'ich brauche hilfe', 'hilfe',
                'come va', 'come stai', 'chi sei', 'puoi aiutarmi', 'ho bisogno di aiuto', 'aiuto', 'sei un bot',
                'hoe gaat het', 'wie ben je', 'kun je me helpen', 'kan je mij helpen', 'ik heb hulp nodig', 'ben je een bot',
                'hur mår du', 'vem är du', 'hvordan har du det', 'hvordan går det', 'kan du hjælpe mig', 'kan du hjelpe meg', 'mitä kuuluu', 'kuka olet',
                'co słychać', 'jak się masz', 'kim jesteś', 'możesz mi pomóc', 'potrzebuję pomocy', 'jak se máš', 'jak se máte', 'kdo jsi', 'můžete mi pomoci', 'hogy vagy', 'ki vagy', 'ce faci', 'cine ești', 'kako si',
                'как дела', 'как ты', 'кто ты', 'ты бот', 'помогите', 'нужна помощь', 'вы можете помочь', 'як справи', 'хто ти', 'как си', 'τι κάνεις', 'ποιος είσαι',
                'nasılsın', 'nasilsin', 'nasılsınız', 'naber', 'kimsin', 'yardım', 'yardım edin', 'كيف حالك', 'كيفك', 'من انت', 'من أنت', 'چطوری', 'חבר', 'מה נשמע', 'מה שלומך', 'מי אתה',
                'apa kabar', 'siapa kamu', 'bạn là ai', 'bạn khỏe không', 'आप कैसे हैं', 'कैसे हो', 'तुम कौन हो', '도와주세요', '누구세요',
            ), true),
            // Scripts written without spaces. Longest first: the order they are taken out in.
            'joined' => array(
                'どうもありがとうございます' => 'thanks', 'ありがとうございました' => 'thanks', 'ありがとうございます' => 'thanks', 'よろしくお願いします' => 'affirm',
                'おはようございます' => 'greet', '承知いたしました' => 'affirm', 'お願いします' => 'affirm', 'わかりました' => 'affirm', '分かりました' => 'affirm',
                'こんにちは' => 'greet', 'こんばんは' => 'greet', 'はじめまして' => 'greet', 'ありがとう' => 'thanks', 'さようなら' => 'thanks', 'すみません' => 'greet',
                '了解です' => 'affirm', 'おはよう' => 'greet', 'もしもし' => 'greet', 'どうも' => 'thanks', 'いいえ' => 'affirm', '了解' => 'affirm', 'はい' => 'affirm',
                '非常感谢' => 'thanks', '谢谢你们' => 'thanks', '早上好' => 'greet', '下午好' => 'greet', '晚上好' => 'greet', '有人吗' => 'greet', '你好吗' => 'greet',
                '謝謝你' => 'thanks', '谢谢你' => 'thanks', '谢谢您' => 'thanks', '不用了' => 'affirm', '知道了' => 'affirm', '明白了' => 'affirm', '没问题' => 'affirm',
                '你好' => 'greet', '您好' => 'greet', '哈喽' => 'greet', '哈囉' => 'greet', '在吗' => 'greet', '谢谢' => 'thanks', '謝謝' => 'thanks', '多谢' => 'thanks',
                '多謝' => 'thanks', '感谢' => 'thanks', '再见' => 'thanks', '再見' => 'thanks', '拜拜' => 'thanks', '好的' => 'affirm', '是的' => 'affirm', '不是' => 'affirm', '可以' => 'affirm',
                'สวัสดี' => 'greet', 'ขอบคุณ' => 'thanks', 'ลาก่อน' => 'thanks', 'โอเค' => 'affirm', 'ครับ' => 'affirm', 'หวัดดี' => 'greet', 'ใช่' => 'affirm', 'ค่ะ' => 'affirm', 'คะ' => 'affirm',
            ),
            'particles' => '好是不嗯在了啊呀的哦吗呢您你们ねよですมากๆนะจ้ะ',
        );

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('mxchat_unanswered_courtesy_words', $lists);
            if (is_array($filtered)) {
                foreach (array('greet', 'thanks', 'affirm', 'filler', 'closing', 'phrases') as $name) {
                    if (isset($filtered[$name]) && is_array($filtered[$name])) {
                        $lists[$name] = $filtered[$name];
                    }
                }
            }
        }

        return $lists;
    }

    private static function word_set($words) {
        return array_fill_keys(preg_split('/\s+/u', trim($words), -1, PREG_SPLIT_NO_EMPTY), true);
    }

    /** Lines the plugin itself stores as a visitor message, which no visitor typed. */
    private static function skip_prefixes() {
        $prefixes = array('[WIZARD_COMPLETE]', 'Completed wizard:');
        if (function_exists('apply_filters')) {
            $prefixes = apply_filters('mxchat_unanswered_skip_prefixes', $prefixes);
        }
        return is_array($prefixes) ? array_filter($prefixes, 'is_string') : array();
    }

    // =====================================================================
    // Building the index
    // =====================================================================

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'mxchat_chat_transcripts';
    }

    private static function ratings_table() {
        global $wpdb;
        return $wpdb->prefix . 'mxchat_session_ratings';
    }

    private static function table_exists($table) {
        global $wpdb;
        static $known = array();
        if (empty($known[$table])) {
            $known[$table] = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table);
        }
        return $known[$table];
    }

    private static function transcripts_ready() {
        global $wpdb;
        static $ready = null;
        if ($ready === null) {
            $table = self::table();
            $ready = self::table_exists($table) && (bool) $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'rag_context'");
        }
        return $ready;
    }

    /** Days looked back. */
    public static function window_days() {
        $days = (int) apply_filters('mxchat_unanswered_days', 90);
        return max(1, min(365, $days));
    }

    /** Chats by administrators are left out unless the site says otherwise. */
    private static function staff_included() {
        return (bool) apply_filters('mxchat_unanswered_include_admin_chats', false);
    }

    private static function multi_bot() {
        return class_exists('MxChat_Multi_Bot_Manager') && class_exists('MxChat_Multi_Bot_Core_Manager')
            && method_exists('MxChat_Multi_Bot_Core_Manager', 'get_available_bots');
    }

    /** id => name of every chatbot, only with the Multi-Bot add-on. */
    private static function bots() {
        static $bots = null;
        if (!self::multi_bot()) {
            return array();
        }
        if ($bots === null) {
            $bots = array();
            foreach ((array) MxChat_Multi_Bot_Core_Manager::get_instance()->get_available_bots() as $id => $name) {
                $id = sanitize_key((string) $id);
                if ($id !== '') {
                    $bots[$id] = wp_strip_all_tags((string) $name);
                }
            }
        }
        return $bots;
    }

    /**
     * The bot a turn is filed under: the recorded one when it is a bot of this site, '' when none was
     * recorded. The recorded id came from the visitor's browser, so any other value is not kept.
     */
    private static function file_bot($recorded) {
        if (!self::multi_bot()) {
            return 'default';
        }
        $recorded = sanitize_key((string) $recorded);
        if ($recorded === 'default' || $recorded === 'testing') {
            return 'default';
        }
        $bots = self::bots();
        return isset($bots[$recorded]) ? $recorded : '';
    }

    private static function signature() {
        return self::RULE_VERSION . '|' . self::window_days() . '|' . (self::staff_included() ? 1 : 0) . '|' . (self::multi_bot() ? 1 : 0);
    }

    private static function load_index() {
        $index = get_option(self::INDEX_OPTION, array());
        if (!is_array($index) || !isset($index['sig']) || $index['sig'] !== self::signature()) {
            $index = array(
                'sig' => self::signature(), 'started' => false, 'hi' => 0, 'lo' => 0, 'floor' => 0, 'done' => false,
                'rated' => 0, 'rated_done' => true, 'items' => '', 'capped' => false, 'open' => 0, 'pruned' => '',
            );
        }
        return $index;
    }

    private static function save_index(array $index, array $before) {
        if ($index !== $before) {
            update_option(self::INDEX_OPTION, $index, false);
        }
    }

    /**
     * Reads rows not read yet: first the ones added since last time, then further back, until the
     * window is covered or the time is up. At least one step runs.
     *
     * @return array The index, with its items.
     */
    private static function scan(array $index, $budget_ms) {
        global $wpdb;
        $started_at = microtime(true);
        if (!self::transcripts_ready()) {
            $index['done'] = true;
            return $index;
        }

        $table = self::table();
        $from  = gmdate('Y-m-d H:i:s', self::window_start());
        $today = gmdate('Y-m-d');

        $max = (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}");
        if (!$index['started']) {
            $index['started'] = true;
            $index['hi'] = $max;
            $index['lo'] = $max + 1;
            $index['done'] = ($max === 0);
        }
        $rated = self::read_ratings($index, $from);
        if ($index['done'] && $max === $index['hi'] && empty($rated) && $index['pruned'] === $today) {
            return $index; // nothing new, and this day's expired lines are out already
        }
        $index['pruned'] = $today;

        $items = self::parse_items($index['items']);
        $seen  = array();
        foreach ($items as $item) {
            $seen[$item['r'] . $item['u']] = true;
        }
        if ($max < $index['hi']) {
            // The newest rows were removed, so their ids can be given out again.
            $index['hi'] = $max;
            $index['lo'] = min($index['lo'], $max + 1);
            $items = array_values(array_filter($items, function ($item) use ($max) {
                return $item['u'] <= $max && $item['b'] <= $max;
            }));
        }
        if (!$index['done'] && !$index['floor']) {
            // Where the window ends, for the progress figure only.
            $index['floor'] = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE timestamp >= %s ORDER BY timestamp ASC LIMIT 1", $from));
        }

        $not_used = '%' . $wpdb->esc_like('"used_for_context":true') . '%';
        $overlap  = true;
        while (true) {
            $forward = $index['hi'] < $max;
            if (!$forward && $index['done']) {
                break;
            }
            // Primary-key order, a bounded number of rows, and the stored record itself only for
            // replies that could count: knowledge marked as used is ruled out by the database.
            $select = "SELECT id, session_id, timestamp,
                CASE WHEN role IN ('bot', 'assistant') AND rag_context IS NOT NULL AND rag_context NOT LIKE %s THEN rag_context ELSE '' END AS rag
                FROM {$table} WHERE ";
            if ($forward) {
                // Step back a little the first time: a row whose insert finished late may sit below the last id read.
                $after = $overlap ? max(0, $index['hi'] - 20) : $index['hi'];
                $overlap = false;
                $rows = $wpdb->get_results($wpdb->prepare($select . 'id > %d ORDER BY id ASC LIMIT %d', $not_used, $after, self::BATCH_ROWS));
            } else {
                $rows = $wpdb->get_results($wpdb->prepare($select . 'id < %d ORDER BY id DESC LIMIT %d', $not_used, $index['lo'], self::BATCH_ROWS));
            }
            if (!is_array($rows) || $wpdb->last_error !== '') {
                break;
            }
            $found = self::read_batch($rows, $from);
            if ($found === null) {
                break; // the chats of this step could not be read: the mark stays, so none is skipped
            }

            if ($forward) {
                $last = end($rows);
                $index['hi'] = ($last && (int) $last->id > $index['hi']) ? (int) $last->id : $max;
            } else {
                $last = end($rows);
                $newest = '';
                foreach ($rows as $row) {
                    if ($row->timestamp > $newest) {
                        $newest = $row->timestamp;
                    }
                }
                if (count($rows) < self::BATCH_ROWS || $newest < $from) {
                    $index['done'] = true;
                }
                if ($last) {
                    $index['lo'] = (int) $last->id;
                }
            }

            foreach ($found as $item) {
                if (!isset($seen[$item['r'] . $item['u']])) {
                    $seen[$item['r'] . $item['u']] = true;
                    $items[] = $item;
                }
            }
            if (!$forward && !$index['done'] && count($items) >= self::MAX_ITEMS) {
                // Full with newer questions: anything further back would be dropped again.
                $index['done'] = true;
                $index['capped'] = true;
            }
            if ((microtime(true) - $started_at) * 1000 >= $budget_ms) {
                break;
            }
        }

        foreach ($rated as $item) {
            if (!isset($seen[$item['r'] . $item['u']])) {
                $seen[$item['r'] . $item['u']] = true;
                $items[] = $item;
            }
        }

        $from_ts = strtotime($from . ' UTC');
        $items = array_values(array_filter($items, function ($item) use ($from_ts) {
            return $item['t'] >= $from_ts;
        }));
        if (count($items) > self::MAX_ITEMS) {
            usort($items, array(__CLASS__, 'newest_first'));
            $items = array_slice($items, 0, self::MAX_ITEMS);
            $index['capped'] = true;
        }
        $index['items'] = self::pack_items($items);

        return $index;
    }

    /** Index lines for the replies of one step that found nothing. Null when their chats could not be read. */
    private static function read_batch(array $rows, $from) {
        $missed = array();
        $max_id = 0;
        foreach ($rows as $row) {
            if ($row->rag === null || $row->rag === '' || $row->timestamp < $from) {
                continue;
            }
            $reply = self::judge_reply($row->rag);
            if ($reply['state'] === 'missed') {
                $missed[$row->session_id][(int) $row->id] = array('rag' => $row->rag, 'bot' => $reply['bot']);
                $max_id = max($max_id, (int) $row->id);
            }
        }
        if (empty($missed)) {
            return array();
        }

        $sessions = self::session_rows(array_keys($missed), $max_id);
        if ($sessions === null) {
            return null;
        }
        $rated_bots = self::multi_bot() ? self::rated_bots(array_keys($missed)) : array();
        $items = array();
        foreach ($sessions as $session_id => $session) {
            $kinds = self::kinds($session);
            foreach ($missed[$session_id] as $bot_row => $info) {
                $turn = self::turn_before($session, $kinds, $bot_row);
                if ($turn === null) {
                    continue;
                }
                $turn['reply_rag'] = $info['rag'];
                $bot = $info['bot'] !== '' ? $info['bot'] : (isset($rated_bots[$session_id]) ? $rated_bots[$session_id] : '');
                $item = self::item_for($turn, $bot_row, $session_id, $bot, 'n');
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }
        return $items;
    }

    /** Index lines for chats rated down since the last time: the last real question before the rating. */
    private static function read_ratings(array &$index, $from) {
        global $wpdb;
        $ratings = self::ratings_table();
        if (!self::table_exists($ratings)) {
            return array();
        }
        // At most 200 a request; the rest follow with the next one. created_at is the site's own time.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, session_id, bot_id, created_at FROM {$ratings}
             WHERE id > %d AND rating_value = -1 AND created_at >= %s ORDER BY id ASC LIMIT 200",
            $index['rated'],
            get_date_from_gmt($from)
        ));
        $index['rated_done'] = !is_array($rows) || count($rows) < 200;
        if (!is_array($rows) || empty($rows)) {
            return array();
        }

        $by_session = array();
        $last = $index['rated'];
        foreach ($rows as $row) {
            $last = max($last, (int) $row->id);
            $by_session[$row->session_id] = $row;
        }
        $sessions = self::session_rows(array_keys($by_session), 0);
        if ($sessions === null) {
            $index['rated_done'] = false;
            return array();
        }
        $index['rated'] = $last;
        $items = array();
        foreach ($sessions as $session_id => $session) {
            $rating = $by_session[$session_id];
            $kinds = self::kinds($session);
            $at = strtotime(get_gmt_from_date($rating->created_at) . ' UTC') + 5;
            for ($i = count($session) - 1; $i >= 0; $i--) {
                $row = $session[$i];
                if (strtotime($row->timestamp . ' UTC') > $at) {
                    continue;
                }
                if ($row->role === 'agent') {
                    break; // the rating is about a person, not the chatbot
                }
                if ($row->role !== 'user' || $row->document > 0) {
                    continue;
                }
                $turn = self::turn_at($session, $kinds, $i);
                $turn['rated_down'] = true;
                $bot_row = 0;
                for ($j = $i + 1; $j < count($session) && $session[$j]->role !== 'user'; $j++) {
                    if ($session[$j]->role === 'bot' || $session[$j]->role === 'assistant') {
                        if ($bot_row === 0 || $session[$j]->has_rag) {
                            $bot_row = (int) $session[$j]->id;
                            if ($session[$j]->has_rag) {
                                break;
                            }
                        }
                    }
                }
                $item = self::item_for($turn, $bot_row, $session_id, $rating->bot_id, 'd');
                if ($item !== null && $item['q'] === 'q') {
                    $items[] = $item;
                    break;
                }
            }
        }
        return $items;
    }

    private static function item_for(array $turn, $bot_row, $session_id, $bot, $reason) {
        $result = self::could_not_answer($turn);
        if ($result['kind'] === 'skip' || empty($result['reasons'])) {
            return null;
        }
        $bot = self::file_bot($bot);
        $letters = array('question' => 'q', 'short' => 's', 'talk' => 't');
        return array(
            'b' => (int) $bot_row,
            'u' => (int) $turn['id'],
            't' => (int) $turn['time'],
            'k' => self::group_key($turn['question'], $bot),
            's' => sprintf('%u', crc32($session_id)),
            'q' => $letters[$result['kind']],
            'r' => $reason,
            'o' => $bot,
        );
    }

    /** The turn whose reply is row $bot_row: the visitor message before it. */
    private static function turn_before(array $session, array $kinds, $bot_row) {
        $live = false;
        for ($i = count($session) - 1; $i >= 0; $i--) {
            $row = $session[$i];
            if ((int) $row->id >= $bot_row) {
                continue;
            }
            if ($row->role === 'agent') {
                $live = true;
            } elseif ($row->role === 'user' && $row->document === 0) {
                $turn = self::turn_at($session, $kinds, $i);
                $turn['live_agent'] = $live;
                return $turn;
            }
        }
        return null;
    }

    private static function turn_at(array $session, array $kinds, $i) {
        $row = $session[$i];
        $time = (int) strtotime($row->timestamp . ' UTC');
        $prev_bot = '';
        $prev_kind = '';
        $document = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($session[$j]->document > 0) {
                if ($document === null) {
                    // The last thing that happened to a document: 1 uploaded, 2 removed.
                    $document = $session[$j]->document === 1 && $time - (int) strtotime($session[$j]->timestamp . ' UTC') <= self::DOCUMENT_TIME;
                }
                continue;
            }
            if ($prev_bot === '' && $session[$j]->role !== 'user' && $session[$j]->role !== 'system') {
                $prev_bot = $session[$j]->message;
            }
            if ($prev_kind === '' && isset($kinds[$j])) {
                $prev_kind = $kinds[$j];
            }
        }
        return array(
            'id'         => (int) $row->id,
            'time'       => $time,
            'question'   => $row->message,
            'prev_bot'   => $prev_bot,
            'prev_kind'  => $prev_kind,
            'by_staff'   => self::is_staff($row),
            'document'   => (bool) $document,
            'live_agent' => false,
            'rated_down' => false,
            'reply_rag'  => null,
        );
    }

    /** Kind of every visitor message of a chat, each judged with what came before it: position => kind. */
    private static function kinds(array $session) {
        $kinds = array();
        $kind = '';
        $prev_bot = '';
        foreach ($session as $j => $row) {
            if ($row->document > 0) {
                continue;
            }
            if ($row->role === 'user') {
                $kind = self::question_kind($row->message, $prev_bot, $kind);
                $kinds[$j] = $kind;
            } elseif ($row->role !== 'system') {
                $prev_bot = $row->message;
            }
        }
        return $kinds;
    }

    /** An administrator's own chat, or one of the Tester add-on's scripted visitors. */
    private static function is_staff($row) {
        static $admins = array();
        static $testers = array(
            'Tech-Savvy User', 'Detail-Oriented User', 'Language Learner', 'Casual Browser', 'Policy Enforcer',
            'Researcher', 'Loyalty Member', 'Gift Buyer', 'Parent or Caregiver',
        );
        if (in_array((string) $row->user_identifier, $testers, true)) {
            return true;
        }
        $user_id = (int) $row->user_id;
        if ($user_id <= 0 || self::staff_included()) {
            return false;
        }
        if (!isset($admins[$user_id])) {
            $admins[$user_id] = user_can($user_id, 'manage_options');
        }
        return $admins[$user_id];
    }

    /**
     * The rows of these chats, oldest first: the visitor's words, and only the end of a reply.
     *
     * @param string[] $session_ids
     * @param int      $up_to Last row id needed, 0 for all.
     * @return array|null session id => rows, null when the database did not answer.
     */
    private static function session_rows(array $session_ids, $up_to) {
        global $wpdb;
        $out = array();
        foreach (array_chunk(array_map('strval', $session_ids), 100) as $chunk) {
            $rows = null;
            if (self::$model_column === null) {
                // The column is newer than some tables; core sets this once it has checked for it.
                self::$model_column = (bool) get_option('mxchat_transcripts_usage_columns');
            }
            if (self::$model_column) {
                // The flag can outlive the column (a restored or copied table), so this try may fail.
                $suppress = $wpdb->suppress_errors(true);
                $rows = $wpdb->get_results(self::session_sql($chunk, $up_to, true));
                $failed = $wpdb->last_error !== '' || !is_array($rows);
                $wpdb->suppress_errors($suppress);
                if ($failed) {
                    self::$model_column = false;
                }
            }
            if (!self::$model_column) {
                $rows = $wpdb->get_results(self::session_sql($chunk, $up_to, false));
            }
            if (!is_array($rows) || $wpdb->last_error !== '') {
                return null;
            }
            foreach ($rows as $row) {
                $row->has_rag = (bool) (int) $row->has_rag;
                $row->document = (int) $row->document;
                $out[$row->session_id][] = $row;
            }
        }
        return $out;
    }

    /** Whether the transcripts table has the model column; null until it has been asked. */
    private static $model_column = null;

    /** The query of session_rows() for one chunk, with or without the column document rows are marked in. */
    private static function session_sql(array $chunk, $up_to, $with_model) {
        global $wpdb;
        $table = self::table();
        $document = '0';
        $args = array();
        if ($with_model) {
            $document = 'CASE WHEN model IS NULL OR model NOT LIKE %s THEN 0 WHEN model = %s THEN 2 ELSE 1 END';
            $args = array($wpdb->esc_like(self::DOCUMENT_ROW) . '%', self::DOCUMENT_ROW . '-removed');
        }
        $in = implode(',', array_fill(0, count($chunk), '%s'));
        $args = array_merge($args, $chunk);
        $limit = '';
        if ($up_to > 0) {
            $limit = ' AND id <= %d';
            $args[] = $up_to;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is literal %s tokens, the rest fixed text.
        return $wpdb->prepare(
            "SELECT id, session_id, role, user_id, user_identifier, timestamp,
                CASE WHEN role = 'user' THEN LEFT(message, 1000) WHEN role IN ('bot', 'assistant', 'agent') THEN RIGHT(message, 200) ELSE '' END AS message,
                CASE WHEN role IN ('bot', 'assistant') AND rag_context IS NOT NULL THEN 1 ELSE 0 END AS has_rag,
                {$document} AS document
             FROM {$table} WHERE session_id IN ({$in}){$limit} ORDER BY id ASC",
            $args
        );
    }

    /** The bot of a chat that was rated, for Multi-Bot sites: the only other place it is recorded. */
    private static function rated_bots(array $session_ids) {
        global $wpdb;
        $ratings = self::ratings_table();
        $out = array();
        if (!self::table_exists($ratings)) {
            return $out;
        }
        foreach (array_chunk(array_map('strval', $session_ids), 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is literal %s tokens.
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT session_id, bot_id FROM {$ratings} WHERE session_id IN ({$in})", $chunk)) as $row) {
                $out[$row->session_id] = (string) $row->bot_id;
            }
        }
        return $out;
    }

    /** Question rows that are still there. Null when the database did not answer. */
    private static function existing_rows(array $ids) {
        global $wpdb;
        $table = self::table();
        $found = array();
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $col = $wpdb->get_col("SELECT id FROM {$table} WHERE id IN ({$in}) AND role = 'user'");
            if ($wpdb->last_error !== '') {
                return null;
            }
            foreach ((array) $col as $id) {
                $found[(int) $id] = true;
            }
        }
        return $found;
    }

    /** Whether everything in the window has been read. */
    private static function complete(array $index) {
        return !empty($index['done']) && !empty($index['rated_done']);
    }

    /** Percent of the window read so far. */
    private static function percent(array $index) {
        if (self::complete($index)) {
            return 100;
        }
        $span = $index['hi'] - $index['floor'] + 1;
        return $span > 0 ? max(1, min(99, (int) round(100 * ($index['hi'] - $index['lo'] + 1) / $span))) : 1;
    }

    /**
     * The index after one bounded read, without questions whose chat is gone.
     *
     * @return array index, items (parsed), groups (the whole window, without short messages).
     */
    private static function refreshed($budget_ms) {
        $before = self::load_index();
        $index  = self::scan($before, $budget_ms);
        $items  = self::parse_items($index['items']);

        if (!empty($items)) {
            $ids = array();
            foreach ($items as $item) {
                $ids[] = $item['u'];
            }
            $alive = self::existing_rows($ids);
            if ($alive !== null) {
                $kept = array();
                foreach ($items as $item) {
                    if (isset($alive[$item['u']])) {
                        $kept[] = $item;
                    }
                }
                if (count($kept) !== count($items)) {
                    $items = $kept;
                    $index['items'] = self::pack_items($items);
                }
            }
        }

        $groups = self::group_items($items, self::state(), self::window_start(), false);
        $counts = self::count_status($groups);
        $index['open'] = $counts['open'];
        self::save_index($index, $before);

        return array('index' => $index, 'items' => $items, 'groups' => $groups);
    }

    private static function window_start() {
        return time() - self::window_days() * DAY_IN_SECONDS;
    }

    // =====================================================================
    // Answered and dismissed
    // =====================================================================

    private static function state() {
        $state = get_option(self::STATE_OPTION, array());
        return is_array($state) ? $state : array();
    }

    /** @param int $value Time answered, minus the time dismissed, or 0 to forget. */
    private static function set_state($key, $value) {
        $state = self::state();
        if ((int) $value === 0) {
            unset($state[$key]);
        } else {
            $state[$key] = (int) $value;
        }
        if (count($state) > self::MAX_STATE) {
            uasort($state, function ($a, $b) {
                return abs((int) $b) - abs((int) $a);
            });
            $state = array_slice($state, 0, self::MAX_STATE, true);
        }
        update_option(self::STATE_OPTION, $state, false);
    }

    private static function key_in_index($key) {
        $index = self::load_index();
        return strpos("\n" . $index['items'], ',' . $key . ',') !== false;
    }

    // =====================================================================
    // Requests from the screen
    // =====================================================================

    private static function may_view() {
        return class_exists('MxChat_Admin') && MxChat_Admin::mxchat_can_view_transcripts();
    }

    /** Adding knowledge needs what the Knowledge screen needs. */
    private static function may_write() {
        return current_user_can('manage_options');
    }

    private static function guard_view() {
        if (!self::may_view()) {
            wp_send_json_error(array('message' => __('You do not have sufficient permissions.', 'mxchat')), 403);
        }
        if (!check_ajax_referer(self::NONCE_VIEW, 'nonce', false)) {
            wp_send_json_error(array('message' => __('This page is out of date. Reload it and try again.', 'mxchat')), 403);
        }
    }

    private static function guard_write() {
        if (!self::may_view() || !self::may_write()) {
            wp_send_json_error(array('message' => __('You do not have sufficient permissions.', 'mxchat')), 403);
        }
        if (!check_ajax_referer(self::NONCE_WRITE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('This page is out of date. Reload it and try again.', 'mxchat')), 403);
        }
    }

    private static function posted_key() {
        $key = isset($_POST['key']) && is_string($_POST['key']) ? sanitize_key(wp_unslash($_POST['key'])) : '';
        if (!preg_match('/^[a-f0-9]{16}$/', $key) || !self::key_in_index($key)) {
            wp_send_json_error(array('message' => __('That question is no longer in the list. Its chat may have been deleted.', 'mxchat')), 404);
        }
        return $key;
    }

    /** List filters from the request, each limited to what the screen offers. */
    private static function posted_filters() {
        $pick = function ($name, array $allowed, $default) {
            $value = isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_key(wp_unslash($_POST[$name])) : $default;
            return in_array($value, $allowed, true) ? $value : $default;
        };
        $search = isset($_POST['search']) && is_string($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '';
        $days = isset($_POST['days']) ? absint($_POST['days']) : 0;
        if ($days < 1 || $days > self::window_days()) {
            $days = self::window_days();
        }
        return array(
            'status' => $pick('status', array('open', 'answered', 'dismissed'), 'open'),
            'reason' => $pick('reason', array('all', 'no_match', 'rated_down'), 'all'),
            'bot'    => isset($_POST['bot']) && is_string($_POST['bot']) ? sanitize_key(wp_unslash($_POST['bot'])) : 'all',
            'days'   => $days,
            'short'  => !empty($_POST['short']) && $_POST['short'] !== '0',
            'search' => function_exists('mb_substr') ? mb_substr($search, 0, 200) : substr($search, 0, 200),
            'page'   => isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1,
        );
    }

    public static function ajax_list() {
        self::guard_view();
        wp_send_json_success(self::build_list(self::posted_filters()));
    }

    public static function ajax_scan() {
        self::guard_view();
        $light = !empty($_POST['light']) && $_POST['light'] !== '0';
        $fresh = self::refreshed($light ? self::BUDGET_LIGHT : self::BUDGET_SCAN);
        wp_send_json_success(array('scan' => self::scan_view($fresh['index']), 'badge' => self::badge($fresh['index'])));
    }

    /** Dismiss a question, or put it back in the list. */
    public static function ajax_set() {
        self::guard_write();
        $key = self::posted_key();
        $to  = isset($_POST['to']) && is_string($_POST['to']) ? sanitize_key(wp_unslash($_POST['to'])) : '';
        if ($to !== 'dismissed' && $to !== 'open') {
            wp_send_json_error(array('message' => __('Choose to dismiss the question or put it back.', 'mxchat')), 400);
        }
        self::set_state($key, $to === 'dismissed' ? -time() : 0);
        wp_send_json_success(self::after_write());
    }

    /**
     * Save an answer as a manual knowledge entry, the way the Knowledge screen's own form does:
     * MxChat_Utils::submit_content_to_db() with that form's arguments, so the embedding, the store
     * (WordPress, Pinecone, document index, Vector Store sync), the bot's namespace and the access
     * role are decided there. Nothing is marked answered unless that returns true.
     */
    public static function ajax_answer() {
        self::guard_write();
        $key = self::posted_key();

        // One line: a question cannot carry a line of its own that reads like the answer.
        $question = isset($_POST['question']) && is_string($_POST['question']) ? trim((string) preg_replace('/\s+/u', ' ', sanitize_textarea_field(wp_unslash($_POST['question'])))) : '';
        $answer   = isset($_POST['answer']) && is_string($_POST['answer']) ? trim(wp_kses_post(wp_unslash($_POST['answer']))) : '';
        if ($question === '') {
            wp_send_json_error(array('message' => __('Write the question this entry answers.', 'mxchat'), 'field' => 'question'), 400);
        }
        if (trim(wp_strip_all_tags($answer)) === '') {
            wp_send_json_error(array('message' => __('Write an answer first.', 'mxchat'), 'field' => 'answer'), 400);
        }

        $bots   = self::bots();
        $bot_id = isset($_POST['bot']) && is_string($_POST['bot']) ? sanitize_key(wp_unslash($_POST['bot'])) : 'default';
        if ($bot_id !== 'default' && !isset($bots[$bot_id])) {
            wp_send_json_error(array('message' => __('That chatbot no longer exists. Choose another one.', 'mxchat'), 'field' => 'bot'), 400);
        }

        $options = array();
        if ($bot_id !== 'default') {
            $options = apply_filters('mxchat_get_bot_options', array(), $bot_id);
        }
        if (!is_array($options) || empty($options)) {
            $options = get_option('mxchat_options', array());
        }
        $preflight = MxChat_Utils::embedding_preflight(is_array($options) ? $options : array());
        if (!$preflight['ok']) {
            wp_send_json_error(array('message' => wp_strip_all_tags((string) $preflight['reason'])), 400);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        @ignore_user_abort(true);

        /* translators: 1: a visitor's question, 2: the answer. Saved as one knowledge base entry. */
        $content = sprintf(__("Question: %1\$s\nAnswer: %2\$s", 'mxchat'), $question, $answer);
        $result  = MxChat_Utils::submit_content_to_db($content, '', $preflight['api_key'], null, $bot_id);
        if ($result !== true) {
            $reason = is_wp_error($result) ? wp_strip_all_tags($result->get_error_message()) : '';
            if ($reason === '') {
                $reason = __('No reason was given.', 'mxchat');
            } elseif (strlen($reason) > 400) {
                $reason = (function_exists('mb_substr') ? mb_substr($reason, 0, 400) : substr($reason, 0, 400)) . '...';
            }
            wp_send_json_error(array(
                /* translators: %s: the reason the knowledge base gave */
                'message' => sprintf(__('The answer was not saved. %s', 'mxchat'), $reason),
            ), 500);
        }

        self::set_state($key, time());
        wp_send_json_success(self::after_write());
    }

    /** Counts for the tabs and the badge after a change, without reading new rows. */
    private static function after_write() {
        $index = self::load_index();
        $items = self::parse_items($index['items']);
        $counts = self::count_status(self::group_items($items, self::state(), self::window_start(), false));
        $before = $index;
        $index['open'] = $counts['open'];
        self::save_index($index, $before);

        $days  = isset($_POST['days']) ? absint($_POST['days']) : 0;
        $short = !empty($_POST['short']) && $_POST['short'] !== '0';
        $since = ($days >= 1 && $days <= self::window_days()) ? time() - $days * DAY_IN_SECONDS : self::window_start();
        return array(
            'counts' => self::count_status(self::group_items($items, self::state(), $since, $short)),
            'badge'  => self::badge($index),
        );
    }

    private static function count_status(array $groups) {
        $counts = array('open' => 0, 'answered' => 0, 'dismissed' => 0);
        foreach ($groups as $group) {
            $counts[$group['status']]++;
        }
        return $counts;
    }

    private static function scan_view(array $index) {
        return array(
            'done'    => self::complete($index),
            'percent' => self::percent($index),
            // Where the reading stands: the screen stops asking when this does not move.
            'at'      => $index['lo'] . ':' . $index['hi'] . ':' . $index['rated'],
        );
    }

    private static function badge(array $index) {
        return array('open' => (int) $index['open'], 'text' => self::badge_text($index));
    }

    private static function badge_text(array $index) {
        if ((int) $index['open'] === 0) {
            return '';
        }
        return number_format_i18n((int) $index['open']) . (self::complete($index) ? '' : '+');
    }

    /** One page of the list. */
    public static function build_list(array $filters) {
        $fresh = self::refreshed(self::BUDGET_LIST);
        $index = $fresh['index'];
        $since = time() - (int) $filters['days'] * DAY_IN_SECONDS;

        $groups = $fresh['groups'];
        if (!empty($filters['short']) || (int) $filters['days'] !== self::window_days()) {
            $groups = self::group_items($fresh['items'], self::state(), $since, !empty($filters['short']));
        }
        $counts = self::count_status($groups);
        $bots_seen = array();
        $matching = array();
        foreach ($groups as $group) {
            $bots_seen[$group['bot']] = true;
            if ($group['status'] !== $filters['status']) {
                continue;
            }
            if ($filters['reason'] === 'no_match' && !isset($group['reasons']['n'])) {
                continue;
            }
            if ($filters['reason'] === 'rated_down' && !isset($group['reasons']['d'])) {
                continue;
            }
            if ($filters['bot'] !== 'all' && $filters['bot'] !== ($group['bot'] === '' ? 'unknown' : $group['bot'])) {
                continue;
            }
            $matching[] = $group;
        }
        if ($filters['search'] !== '') {
            $matching = self::search_groups($matching, $filters['search']);
        }

        $total = count($matching);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page  = min(max(1, (int) $filters['page']), $pages);
        $slice = array_slice($matching, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return array(
            'items'  => self::present($slice),
            'total'  => $total,
            'page'   => $page,
            'pages'  => $pages,
            'from'   => $total === 0 ? 0 : ($page - 1) * self::PER_PAGE + 1,
            'to'     => min($total, $page * self::PER_PAGE),
            'counts' => $counts,
            'badge'  => self::badge($index),
            'scan'   => self::scan_view($index),
            'capped' => (bool) $index['capped'],
            'unknown_bot' => isset($bots_seen['']),
        );
    }

    /** Groups whose question contains the words typed. The text is read from the transcript rows. */
    private static function search_groups(array $groups, $search) {
        global $wpdb;
        $table = self::table();
        // Messages are stored with a slash before a quote, so a quote matches with or without one.
        $like = '%' . str_replace(array("'", '"'), '%', $wpdb->esc_like($search)) . '%';
        $ids = array();
        foreach ($groups as $group) {
            $ids[] = (int) $group['u'];
        }
        $found = array();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $col = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE id IN ({$in}) AND message LIKE %s", $like));
            foreach ((array) $col as $id) {
                $found[(int) $id] = true;
            }
        }
        $out = array();
        foreach ($groups as $group) {
            if (isset($found[(int) $group['u']])) {
                $out[] = $group;
            }
        }
        return $out;
    }

    /** What the screen shows for each group. All text is plain; the script only ever sets it as text. */
    private static function present(array $groups) {
        global $wpdb;
        if (empty($groups)) {
            return array();
        }
        $table = self::table();
        $user_ids = array();
        $bot_ids  = array();
        foreach ($groups as $group) {
            $user_ids[] = (int) $group['u'];
            if ($group['b'] > 0) {
                $bot_ids[] = (int) $group['b'];
            }
        }

        $questions = array();
        $in = implode(',', $user_ids);
        foreach ((array) $wpdb->get_results("SELECT id, session_id, LEFT(message, 2400) AS message, timestamp FROM {$table} WHERE id IN ({$in})") as $row) {
            $questions[(int) $row->id] = $row;
        }
        $replies = array();
        if (!empty($bot_ids)) {
            $in = implode(',', $bot_ids);
            foreach ((array) $wpdb->get_results("SELECT id, LEFT(message, 1200) AS message, rag_context FROM {$table} WHERE id IN ({$in})") as $row) {
                $replies[(int) $row->id] = $row;
            }
        }
        $feedback = self::feedback_for($groups, $questions);
        $bots = self::bots();

        $items = array();
        foreach ($groups as $group) {
            if (!isset($questions[$group['u']])) {
                continue;
            }
            $row   = $questions[$group['u']];
            $reply = isset($replies[$group['b']]) ? $replies[$group['b']] : null;
            $judged = self::judge_reply($reply ? $reply->rag_context : null);
            $source = self::source_view($judged);
            $local  = strtotime(get_date_from_gmt($row->timestamp));
            $format = get_option('date_format') . ' ' . get_option('time_format');
            $items[] = array(
                'key'        => $group['key'],
                'question'   => self::cut(self::plain_text($row->message), 600),
                'original'   => self::cut(self::plain_text($row->message), 2000),
                'suggested'  => self::suggested_question($row->message),
                'status'     => $group['status'],
                'short'      => (bool) $group['short'],
                'again'      => (bool) $group['again'],
                'marked'     => $group['mark'] > 0 ? date_i18n(get_option('date_format'), strtotime(get_date_from_gmt(gmdate('Y-m-d H:i:s', $group['mark'])))) : '',
                'chats'      => (int) $group['chats'],
                /* translators: %s: a length of time, such as "2 hours" */
                'when'       => sprintf(__('%s ago', 'mxchat'), human_time_diff($group['t'])),
                'when_full'  => date_i18n($format, $local),
                'bot'        => $group['bot'],
                'bot_name'   => self::bot_label($group['bot'], $bots),
                'reasons'    => array_values(array_filter(array(isset($group['reasons']['n']) ? 'no_match' : '', isset($group['reasons']['d']) ? 'rated_down' : ''))),
                'why'        => self::why_text($group, $judged),
                'restricted' => $judged['why'] === 'restricted',
                'source'     => isset($group['reasons']['n']) ? $source : null,
                'reply'      => $reply ? self::cut(self::plain_text($reply->message), 320) : '',
                'feedback'   => isset($feedback[$row->session_id]) && isset($group['reasons']['d']) ? $feedback[$row->session_id] : '',
                'session'    => (string) $row->session_id,
                'message_id' => (int) $row->id,
                'reply_id'   => ($reply && $reply->rag_context !== null && $reply->rag_context !== '') ? (int) $reply->id : 0,
            );
        }
        return $items;
    }

    /** What visitors wrote with a thumbs-down, for the chats shown. */
    private static function feedback_for(array $groups, array $questions) {
        global $wpdb;
        $ratings = self::ratings_table();
        $sessions = array();
        foreach ($groups as $group) {
            if (isset($group['reasons']['d']) && isset($questions[$group['u']])) {
                $sessions[] = (string) $questions[$group['u']]->session_id;
            }
        }
        $out = array();
        if (empty($sessions) || !self::table_exists($ratings)) {
            return $out;
        }
        $in = implode(',', array_fill(0, count($sessions), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is literal %s tokens.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT session_id, rating_feedback FROM {$ratings} WHERE rating_value = -1 AND session_id IN ({$in})", $sessions));
        foreach ((array) $rows as $row) {
            $text = self::cut(self::plain_text((string) $row->rating_feedback), 300);
            if ($text !== '') {
                $out[$row->session_id] = $text;
            }
        }
        return $out;
    }

    /** One or two sentences saying why a question is in the list. */
    private static function why_text(array $group, array $judged) {
        $lines = array();
        if (isset($group['reasons']['n'])) {
            if ($judged['why'] === 'restricted') {
                /* translators: 1: a percentage, 2: a user role such as "Customer" */
                $lines[] = sprintf(__('An entry matched at %1$s, but it is limited to %2$s and this visitor could not see it.', 'mxchat'), self::percent_text($judged['best']), self::role_label($judged['role']));
            } elseif ($judged['why'] === 'below' && $judged['need'] !== null) {
                /* translators: 1: a percentage, 2: a percentage */
                $lines[] = sprintf(__('The closest entry matched at %1$s, and %2$s is needed.', 'mxchat'), self::percent_text($judged['best']), self::percent_text($judged['need']));
            } elseif ($judged['why'] === 'below') {
                /* translators: %s: a percentage */
                $lines[] = sprintf(__('The closest entry matched at %s, and nothing was used.', 'mxchat'), self::percent_text($judged['best']));
            } else {
                $lines[] = __('The search returned nothing: the knowledge base has nothing close, is empty for this chatbot or could not be reached.', 'mxchat');
            }
            if ($judged['tool_failed']) {
                $lines[] = __('A tool was tried and failed.', 'mxchat');
            }
        }
        if (isset($group['reasons']['d'])) {
            $lines[] = __('The visitor rated this chat down. This was the last question before the rating.', 'mxchat');
        }
        return implode(' ', $lines);
    }

    /** The closest entry as a label, with a link when it is a page. */
    private static function source_view(array $judged) {
        if ($judged['best'] === null) {
            return null;
        }
        $source = trim($judged['source']);
        $preview = self::cut(self::plain_text($judged['preview']), 90);
        if (preg_match('#^https?://#i', $source)) {
            $label = preg_replace('#^https?://(?:www\.)?#i', '', rtrim($source, '/'));
            return array('label' => self::cut((string) $label, 80), 'url' => esc_url_raw($source, array('http', 'https')));
        }
        if (stripos($source, 'upload://') === 0) {
            return array('label' => self::cut(rawurldecode(basename($source)), 80), 'url' => '');
        }
        if ($source === '' || stripos($source, 'mxchat://') === 0) {
            $source = $preview;
        }
        $source = self::cut(self::plain_text($source), 90);
        return $source === '' ? null : array('label' => $source, 'url' => '');
    }

    private static function bot_label($bot, array $bots) {
        if (empty($bots)) {
            return '';
        }
        if ($bot === '') {
            return __('Chatbot not recorded', 'mxchat');
        }
        return isset($bots[$bot]) ? $bots[$bot] : $bot;
    }

    private static function role_label($role) {
        if ($role === 'logged_in') {
            return __('signed-in users', 'mxchat');
        }
        $names = wp_roles()->get_names();
        if (isset($names[$role])) {
            return function_exists('translate_user_role') ? translate_user_role($names[$role]) : $names[$role];
        }
        return $role !== '' ? $role : __('a user role', 'mxchat');
    }

    /** A similarity as a percentage, 0 to 100: two unrelated texts (or vectors of two different embedding models) can score below zero. */
    private static function percent_text($value) {
        return number_format_i18n((int) round(100 * max(0.0, min(1.0, (float) $value)))) . '%';
    }

    private static function cut($text, $max) {
        if (self::length($text) <= $max) {
            return $text;
        }
        return preg_match('/^.{0,' . (int) $max . '}/us', $text, $part) ? rtrim($part[0]) . '...' : $text;
    }

    // =====================================================================
    // The section
    // =====================================================================

    /** Text of the sidebar badge, from the last visit's count: the page itself reads no chats for it. */
    public static function nav_badge() {
        return self::badge_text(self::load_index());
    }

    public static function enqueue($plugin_url, $version) {
        if (!self::may_view()) {
            return;
        }
        wp_enqueue_style('mxchat-unanswered-css', $plugin_url . 'css/mxchat-unanswered.css', array('mxchat-chat-transcripts-css'), $version);
        wp_enqueue_script('mxchat-unanswered-js', $plugin_url . 'js/mxchat-unanswered.js', array('mxchat-transcripts-js'), $version, true);
        wp_localize_script('mxchat-unanswered-js', 'mxchatUnanswered', self::script_data());
    }

    private static function script_data() {
        $write = self::may_write();
        $data = array(
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'nonce'     => wp_create_nonce(self::NONCE_VIEW),
            'canWrite'  => $write ? '1' : '0',
            'days'      => self::window_days(),
            'bots'      => array(),
            'knowledge' => $write ? admin_url('admin.php?page=mxchat-prompts') : '',
            'i18n'      => array(
                'noMatch'       => __('No match', 'mxchat'),
                'restricted'    => __('Restricted entry', 'mxchat'),
                'ratedDown'     => __('Rated down', 'mxchat'),
                'shortMessage'  => __('Short message', 'mxchat'),
                /* translators: %s: a number of chats, always more than one */
                'chats'         => __('Asked in %s chats', 'mxchat'),
                /* translators: %s: how long ago, such as "2 hours ago" */
                'lastAsked'     => __('Last asked %s', 'mxchat'),
                /* translators: %s: how long ago, such as "2 hours ago" */
                'asked'         => __('Asked %s', 'mxchat'),
                'closest'       => __('Closest entry:', 'mxchat'),
                'feedback'      => __('Visitor wrote:', 'mxchat'),
                /* translators: %s: a date */
                'again'         => __('You answered this on %s and it came up again since.', 'mxchat'),
                /* translators: %s: a date */
                'answeredOn'    => __('Answered on %s', 'mxchat'),
                /* translators: %s: a date */
                'dismissedOn'   => __('Dismissed on %s', 'mxchat'),
                'addAnswer'     => __('Add answer', 'mxchat'),
                'dismiss'       => __('Dismiss', 'mxchat'),
                'restore'       => __('Put back', 'mxchat'),
                'viewChat'      => __('View chat', 'mxchat'),
                'matchDetails'  => __('Match details', 'mxchat'),
                'replied'       => __('What the chatbot replied', 'mxchat'),
                'questionLabel' => __('Question', 'mxchat'),
                'questionHelp'  => __('A suggestion from the visitor\'s words, shortened and without web or mail addresses. It is saved as knowledge, so read it before you save, and take out names and order numbers.', 'mxchat'),
                'original'      => __('As the visitor wrote it', 'mxchat'),
                'answerLabel'   => __('Answer', 'mxchat'),
                'answerHint'    => __('Write it the way the chatbot should say it.', 'mxchat'),
                'botLabel'      => __('Save to', 'mxchat'),
                'botUnknown'    => __('MxChat did not record which chatbot this was asked to.', 'mxchat'),
                'botShared'     => __('This chatbot answers from the WordPress database, which all chatbots share.', 'mxchat'),
                'vectorNote'    => __('This chatbot searches an OpenAI Vector Store. It can use a new entry only after the next import there (Knowledge, OpenAI Vector Store).', 'mxchat'),
                'saveHint'      => __('Saved to the knowledge base as a manual entry that every visitor\'s chat can use.', 'mxchat'),
                'save'          => __('Save answer', 'mxchat'),
                'saving'        => __('Saving...', 'mxchat'),
                'cancel'        => __('Cancel', 'mxchat'),
                'saved'         => __('Answer saved to the knowledge base.', 'mxchat'),
                'openKnowledge' => __('Open Knowledge', 'mxchat'),
                'dismissed'     => __('Dismissed.', 'mxchat'),
                'restored'      => __('Put back in the list.', 'mxchat'),
                'undo'          => __('Undo', 'mxchat'),
                'writeAnswer'   => __('Write an answer first.', 'mxchat'),
                'writeQuestion' => __('Write the question this entry answers.', 'mxchat'),
                'failed'        => __('The request did not go through. Nothing was changed. Try again.', 'mxchat'),
                'saveFailed'    => __('The connection was lost before the answer was confirmed. Look in Knowledge before saving it again.', 'mxchat'),
                'loadFailed'    => __('The list could not be loaded.', 'mxchat'),
                'retry'         => __('Try again', 'mxchat'),
                /* translators: %s: a percentage */
                'reading'       => __('Reading your chats, %s done. Newer questions are listed first.', 'mxchat'),
                /* translators: %s: a percentage */
                'stopped'       => __('Reading your chats stopped at %s: the server did not get any further. Older questions may be missing from this list.', 'mxchat'),
                'capped'        => __('Only the newest questions are kept in this list.', 'mxchat'),
                /* translators: 1: first row, 2: last row, 3: total */
                'range'         => __('%1$s-%2$s of %3$s questions', 'mxchat'),
                /* translators: 1: current page, 2: number of pages */
                'pageOf'        => __('%1$s / %2$s', 'mxchat'),
                'prev'          => __('Previous page', 'mxchat'),
                'next'          => __('Next page', 'mxchat'),
                'emptyOpen'     => __('Nothing to answer', 'mxchat'),
                /* translators: %s: a number of days */
                'emptyOpenText' => __('Apart from very short messages, no question from the last %s days went without a match, and no chat was rated down. Chats by administrators are left out, so test as a visitor.', 'mxchat'),
                'emptyHandled'  => __('Nothing left to answer', 'mxchat'),
                /* translators: 1: a number of days, 2: how many were answered, 3: how many were dismissed */
                'emptyHandledText' => __('Every question from the last %1$s days is handled: %2$s answered, %3$s dismissed. A question you answered comes back if it finds nothing again.', 'mxchat'),
                'emptyAnswered' => __('No answered questions yet', 'mxchat'),
                'emptyAnsweredText' => __('Questions you answer from this list move here.', 'mxchat'),
                'emptyDismissed' => __('No dismissed questions', 'mxchat'),
                'emptyDismissedText' => __('Dismiss a question that needs no answer and it stays out of the list, however often it is asked.', 'mxchat'),
                'emptyFiltered' => __('No questions match these filters', 'mxchat'),
                'clear'         => __('Clear filters', 'mxchat'),
                'stoppedTitle'  => __('Reading your chats stopped', 'mxchat'),
                'stoppedText'   => __('Whether there are questions to answer is not known yet. Try again above, or come back later.', 'mxchat'),
                'readingTitle'  => __('Reading your chats', 'mxchat'),
                'readingText'   => __('This happens once. Questions appear here as they are found.', 'mxchat'),
            ),
        );
        if ($write) {
            $data['writeNonce'] = wp_create_nonce(self::NONCE_WRITE);
            $data['bots'] = self::bot_choices();
        }
        return $data;
    }

    /** Where an answer can be saved, with what the owner should know about each place. */
    private static function bot_choices() {
        $bots = self::bots();
        $multi = !empty($bots);
        if (!$multi) {
            $bots = array('default' => __('Default bot', 'mxchat'));
        } elseif (!isset($bots['default'])) {
            $bots = array('default' => __('Default bot', 'mxchat')) + $bots;
        }

        $vector_options = get_option('mxchat_openai_vectorstore_options', array());
        $vector_on = is_array($vector_options) && isset($vector_options['mxchat_use_openai_vectorstore']) && $vector_options['mxchat_use_openai_vectorstore'] === '1';
        // The Knowledge screen's own answers to "which store does this bot search".
        if (($multi || $vector_on) && !function_exists('mxchat_knowledge_vectorstore_notice_state')) {
            $file = plugin_dir_path(__FILE__) . 'admin-knowledge-page.php';
            if (is_readable($file)) {
                require_once $file;
            }
        }

        $choices = array();
        foreach ($bots as $id => $name) {
            $shared = false;
            $vector = false;
            if ($multi && function_exists('mxchat_knowledge_bot_uses_shared_database')) {
                $shared = (bool) mxchat_knowledge_bot_uses_shared_database($id);
            }
            if ($id === 'default') {
                $vector = $vector_on && function_exists('mxchat_knowledge_vectorstore_notice_state')
                    && in_array(mxchat_knowledge_vectorstore_notice_state(), array('synced', 'unsynced'), true);
            } else {
                $config = apply_filters('mxchat_get_bot_vectorstore_config', array(), $id);
                $vector = is_array($config) && !empty($config['use_vectorstore']);
            }
            $choices[] = array('id' => (string) $id, 'name' => (string) $name, 'shared' => $shared, 'vector' => $vector);
        }
        return $choices;
    }

    /** The section itself. The list, the panel and every state are drawn by js/mxchat-unanswered.js. */
    public static function render_section() {
        $days = self::window_days();
        $bots = self::bots();
        $periods = array();
        foreach (array(7, 30, 90) as $period) {
            if ($period < $days) {
                $periods[] = $period;
            }
        }
        $periods[] = $days;
        ?>
            <!-- Unanswered Section (plan 5ea6e4) -->
            <div id="unanswered" class="mxch-section">
                <div class="mxch-content-header">
                    <h1 class="mxch-content-title"><?php esc_html_e('Unanswered questions', 'mxchat'); ?></h1>
                    <p class="mxch-content-subtitle"><?php esc_html_e('What visitors asked that your chatbot found nothing for, and chats they rated down. Write the answer here and the chatbot can use it in its next chat.', 'mxchat'); ?></p>
                </div>

                <div class="mxch-card mxch-unanswered-card">
                    <div class="mxch-unanswered-tabs" role="group" aria-label="<?php esc_attr_e('Show', 'mxchat'); ?>">
                        <button type="button" class="mxch-unanswered-tab is-active" data-status="open" aria-pressed="true">
                            <span><?php esc_html_e('Open', 'mxchat'); ?></span> <span class="mxch-unanswered-tab-count" data-count="open"></span>
                        </button>
                        <button type="button" class="mxch-unanswered-tab" data-status="answered" aria-pressed="false">
                            <span><?php esc_html_e('Answered', 'mxchat'); ?></span> <span class="mxch-unanswered-tab-count" data-count="answered"></span>
                        </button>
                        <button type="button" class="mxch-unanswered-tab" data-status="dismissed" aria-pressed="false">
                            <span><?php esc_html_e('Dismissed', 'mxchat'); ?></span> <span class="mxch-unanswered-tab-count" data-count="dismissed"></span>
                        </button>
                    </div>

                    <div class="mxch-leads-filters mxch-unanswered-filters">
                        <div class="mxch-search-wrapper">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="text" id="mxch-unanswered-search" class="mxch-search-input" maxlength="200" placeholder="<?php esc_attr_e('Search questions...', 'mxchat'); ?>" aria-label="<?php esc_attr_e('Search questions', 'mxchat'); ?>">
                        </div>
                        <select id="mxch-unanswered-reason" class="mxch-select" aria-label="<?php esc_attr_e('Reason', 'mxchat'); ?>">
                            <option value="all"><?php esc_html_e('All reasons', 'mxchat'); ?></option>
                            <option value="no_match"><?php esc_html_e('No match', 'mxchat'); ?></option>
                            <option value="rated_down"><?php esc_html_e('Rated down', 'mxchat'); ?></option>
                        </select>
                        <?php if (count($bots) > 1): ?>
                        <select id="mxch-unanswered-bot" class="mxch-select" aria-label="<?php esc_attr_e('Chatbot', 'mxchat'); ?>">
                            <option value="all"><?php esc_html_e('All chatbots', 'mxchat'); ?></option>
                            <?php foreach ($bots as $bot_id => $bot_name): ?>
                            <option value="<?php echo esc_attr($bot_id); ?>"><?php echo esc_html($bot_name); ?></option>
                            <?php endforeach; ?>
                            <option value="unknown"><?php esc_html_e('Chatbot not recorded', 'mxchat'); ?></option>
                        </select>
                        <?php endif; ?>
                        <select id="mxch-unanswered-days" class="mxch-select" aria-label="<?php esc_attr_e('Period', 'mxchat'); ?>">
                            <?php foreach ($periods as $period): ?>
                            <option value="<?php echo esc_attr($period); ?>" <?php selected($period, $days); ?>><?php
                                /* translators: %s: a number of days */
                                echo esc_html(sprintf(_n('Last %s day', 'Last %s days', $period, 'mxchat'), number_format_i18n($period)));
                            ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="mxch-bulk-select-all mxch-unanswered-short">
                            <input type="checkbox" id="mxch-unanswered-short">
                            <span><?php esc_html_e('Short messages', 'mxchat'); ?></span>
                        </label>
                    </div>

                    <div class="mxch-unanswered-progress" id="mxch-unanswered-progress" hidden>
                        <div class="mxch-progress-bar"><div class="mxch-progress-bar-fill" id="mxch-unanswered-progress-fill"></div></div>
                        <div class="mxch-unanswered-progress-row">
                            <p class="mxch-unanswered-progress-text" id="mxch-unanswered-progress-text" tabindex="-1"></p>
                            <button type="button" class="mxch-btn mxch-btn-secondary mxch-btn-sm" id="mxch-unanswered-resume" hidden><?php esc_html_e('Try again', 'mxchat'); ?></button>
                        </div>
                    </div>

                    <div class="mxch-unanswered-live" id="mxch-unanswered-live" role="status" aria-live="polite"></div>
                    <ul class="mxch-unanswered-list" id="mxch-unanswered-list"></ul>

                    <div class="mxch-panel-footer mxch-unanswered-footer">
                        <span class="mxch-leads-count" id="mxch-unanswered-count"></span>
                        <div class="mxch-pagination-simple" id="mxch-unanswered-pagination"></div>
                    </div>
                </div>

                <details class="mxch-disclosure">
                    <summary class="mxch-disclosure-summary">
                        <span class="mxch-disclosure-summary-text"><?php esc_html_e('What counts as unanswered', 'mxchat'); ?></span>
                    </summary>
                    <div class="mxch-disclosure-body mxch-unanswered-notes">
                        <p><?php esc_html_e('A question is listed when the chatbot replied and nothing from the knowledge base was used, or when the visitor rated the chat down. Visitors rate the whole chat, so the last question before the rating is shown.', 'mxchat'); ?></p>
                        <p><?php esc_html_e('Left out: chats by administrators, questions a live agent took, replies a tool or an Action gave, images, questions asked after the visitor uploaded a document, forms, and contact details.', 'mxchat'); ?></p>
                        <p><?php
                            /* translators: %s: a number of chats */
                            echo esc_html(sprintf(__('Greetings, thanks and messages of one or two words are hidden. A short message shows once visitors in %s chats have sent it, or when you tick Short messages.', 'mxchat'), number_format_i18n(self::SHORT_MIN_CHATS)));
                        ?></p>
                        <p><?php esc_html_e('Not every question here went badly. MxChat does not record when a reply came from your AI instructions or from the page the visitor was on. Dismiss such a question once and it stays out of the list.', 'mxchat'); ?></p>
                        <p><?php esc_html_e('Replies saved before MxChat 3.2.20 that found nothing at all left no record, so they are not listed. With an OpenAI Vector Store a question is listed only when the store returned nothing, because it has no match threshold.', 'mxchat'); ?></p>
                    </div>
                </details>
            </div>
        <?php
    }
}

if (function_exists('add_action')) {
    MxChat_Unanswered::init();
}
