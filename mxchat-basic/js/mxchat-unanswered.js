/**
 * Transcripts, Unanswered section (plan 5ea6e4).
 *
 * Draws the list, the filters and the in-place answer panel. Visitor text is only ever set with
 * textContent or as a field's value, and a link's address is used only when it starts with
 * http:// or https://, so nothing a visitor wrote can become markup here.
 */
(function () {
    'use strict';

    var cfg = window.mxchatUnanswered;
    var root = document.getElementById('unanswered');
    if (!cfg || !root) {
        return;
    }

    var t = cfg.i18n;
    var canWrite = cfg.canWrite === '1';
    var allDays = String(cfg.days);

    var els = {
        list: byId('list'), live: byId('live'), count: byId('count'), pages: byId('pagination'),
        search: byId('search'), reason: byId('reason'), bot: byId('bot'), days: byId('days'), short: byId('short'),
        progress: byId('progress'), fill: byId('progress-fill'), progressText: byId('progress-text'), resume: byId('resume'),
        tabs: root.querySelectorAll('.mxch-unanswered-tab'),
        badge: document.getElementById('mxch-unanswered-nav-badge')
    };

    var state = {
        status: 'open', page: 1, loaded: false, request: 0, scanning: false, stale: false,
        scan: null,      // how much of the window has been read
        stoppedAt: null, // the position reading could not get past
        counts: { open: 0, answered: 0, dismissed: 0 },
        open: null,      // the row whose panel is open
        drafts: {}       // what was typed and not saved, kept while paging
    };

    function byId(name) {
        return document.getElementById('mxch-unanswered-' + name);
    }

    // ----- small helpers ---------------------------------------------------------------------

    function fill(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        return String(text).replace(/%(?:(\d+)\$)?s/g, function (m, n) {
            return n ? args[n - 1] : args.shift();
        });
    }

    /** Element.matches() for a selector an older browser may not know (it then counts as a match). */
    function matches(el, selector) {
        try {
            return !!el && el.matches(selector);
        } catch (e) {
            return true;
        }
    }

    function make(tag, className, text) {
        var el = document.createElement(tag);
        if (className) {
            el.className = className;
        }
        if (text !== undefined && text !== null) {
            el.textContent = text;
        }
        return el;
    }

    function button(className, text) {
        var el = make('button', className, text);
        el.type = 'button';
        return el;
    }

    var ICONS = {
        done: '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        inbox: '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        search: '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
        alert: '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
        warn: '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>'
    };

    // Fixed drawings only: never called with anything that came from a chat.
    function icon(name, size, className) {
        var holder = document.createElement('span');
        holder.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[name] + '</svg>';
        var svg = holder.firstChild;
        if (className) {
            svg.setAttribute('class', className);
        }
        return svg;
    }

    function notice(kind, text) {
        var box = make('div', 'mxch-notice mxch-notice-' + kind);
        box.appendChild(icon(kind === 'warning' ? 'warn' : 'alert', 18, 'mxch-notice-icon'));
        box.appendChild(make('div', 'mxch-notice-body', text));
        return box;
    }

    function say(text) {
        els.live.textContent = '';
        window.setTimeout(function () { els.live.textContent = text; }, 30);
    }

    function post(action, data, write) {
        var body = new FormData();
        body.append('action', 'mxchat_unanswered_' + action);
        body.append('nonce', write ? cfg.writeNonce : cfg.nonce);
        Object.keys(data || {}).forEach(function (name) { body.append(name, data[name]); });
        return window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) {
                return response.json().then(function (json) {
                    if (json && json.success) {
                        return json.data;
                    }
                    throw { message: (json && json.data && json.data.message) || '', field: json && json.data && json.data.field };
                }, function () {
                    throw { message: '', lost: true };
                });
            }, function () {
                throw { message: '', lost: true };
            });
    }

    function filters() {
        return {
            status: state.status,
            reason: els.reason.value,
            bot: els.bot ? els.bot.value : 'all',
            days: els.days.value,
            short: els.short.checked ? '1' : '0',
            search: els.search.value.trim(),
            page: state.page
        };
    }

    function filtered() {
        var f = filters();
        return f.reason !== 'all' || f.bot !== 'all' || f.days !== allDays || f.search !== '';
    }

    // ----- counts, badge, progress -----------------------------------------------------------

    function showBadge(badge) {
        if (!els.badge || !badge) {
            return;
        }
        els.badge.textContent = badge.text;
        els.badge.hidden = badge.text === '';
    }

    function showCounts(counts) {
        Array.prototype.forEach.call(els.tabs, function (tab) {
            var box = tab.querySelector('.mxch-unanswered-tab-count');
            box.textContent = counts ? String(counts[tab.getAttribute('data-status')]) : '';
        });
    }

    function showProgress(scan) {
        state.scan = scan;
        var busy = scan && !scan.done;
        var stopped = busy && state.stoppedAt !== null && scan.at === state.stoppedAt;
        els.progress.hidden = !busy;
        els.resume.hidden = !stopped;
        if (busy) {
            els.fill.style.width = scan.percent + '%';
            els.progressText.textContent = fill(stopped ? t.stopped : t.reading, scan.percent + '%');
        }
    }

    // ----- the list --------------------------------------------------------------------------

    function load(quiet) {
        var request = ++state.request;
        state.loaded = true;
        state.stale = false;
        if (!quiet) {
            els.list.setAttribute('aria-busy', 'true');
            if (!els.list.firstChild) {
                var wait = make('li', 'mxch-unanswered-state');
                wait.appendChild(make('span', 'spinner is-active'));
                els.list.appendChild(wait);
            }
        }
        return post('list', filters()).then(function (data) {
            if (request !== state.request) {
                return;
            }
            draw(data);
            keepReading(data.scan);
        }, function (error) {
            if (request !== state.request) {
                return;
            }
            els.list.removeAttribute('aria-busy');
            if (quiet) {
                return;
            }
            var again = button('mxch-btn mxch-btn-secondary mxch-btn-sm', t.retry);
            again.addEventListener('click', function () { load(false); });
            drawState('alert', t.loadFailed, error.message || t.failed, again);
        });
    }

    function draw(data) {
        closePanel();
        state.page = data.page;
        els.list.removeAttribute('aria-busy');
        state.counts = data.counts;
        showCounts(data.counts);
        showBadge(data.badge);
        showProgress(data.scan);
        els.list.textContent = '';
        if (!data.items.length) {
            drawEmpty(data.scan, data.counts);
        } else {
            data.items.forEach(function (item) { els.list.appendChild(row(item)); });
        }
        els.count.textContent = data.total ? fill(t.range, data.from, data.to, data.total) + (data.capped ? ' ' + t.capped : '') : '';
        drawPages(data.page, data.pages);
    }

    function drawState(iconName, title, text, action) {
        els.list.textContent = '';
        var box = make('li', 'mxch-unanswered-state');
        box.appendChild(icon(iconName, 32, 'mxch-unanswered-state-icon'));
        box.appendChild(make('p', 'mxch-unanswered-state-title', title));
        box.appendChild(make('p', 'mxch-unanswered-state-text', text));
        if (action) {
            box.appendChild(action);
        }
        els.list.appendChild(box);
        els.count.textContent = '';
        els.pages.textContent = '';
    }

    function drawEmpty(scan, counts) {
        if (filtered()) {
            var clear = button('mxch-btn mxch-btn-secondary mxch-btn-sm', t.clear);
            clear.addEventListener('click', function () {
                els.search.value = '';
                els.reason.value = 'all';
                els.days.value = allDays;
                if (els.bot) {
                    els.bot.value = 'all';
                }
                state.page = 1;
                load(false);
            });
            drawState('search', t.emptyFiltered, '', clear);
        } else if (scan && !scan.done && state.status === 'open') {
            if (state.stoppedAt === scan.at) {
                drawState('alert', t.stoppedTitle, t.stoppedText);
            } else {
                drawState('inbox', t.readingTitle, t.readingText);
            }
        } else if (state.status === 'answered') {
            drawState('inbox', t.emptyAnswered, t.emptyAnsweredText);
        } else if (state.status === 'dismissed') {
            drawState('inbox', t.emptyDismissed, t.emptyDismissedText);
        } else if (counts.answered + counts.dismissed > 0) {
            // Nothing open because it was dealt with, which is not the same as nothing asked.
            drawState('done', t.emptyHandled, fill(t.emptyHandledText, allDays, counts.answered, counts.dismissed));
        } else {
            drawState('done', t.emptyOpen, fill(t.emptyOpenText, allDays));
        }
    }

    function drawPages(page, pages) {
        els.pages.textContent = '';
        if (pages <= 1) {
            return;
        }
        var box = make('div', 'mxch-pagination-btns');
        function step(to, sign, label) {
            var el = button('mxch-page-btn', sign);
            el.setAttribute('aria-label', label);
            el.addEventListener('click', function () {
                state.page = to;
                load(false).then(function () { root.querySelector('.mxch-unanswered-card').scrollIntoView({ block: 'start' }); });
            });
            return el;
        }
        if (page > 1) {
            box.appendChild(step(page - 1, '«', t.prev));
        }
        box.appendChild(make('span', 'mxch-page-info', fill(t.pageOf, page, pages)));
        if (page < pages) {
            box.appendChild(step(page + 1, '»', t.next));
        }
        els.pages.appendChild(box);
    }

    // ----- one question ----------------------------------------------------------------------

    function row(item) {
        var li = make('li', 'mxch-unanswered-row');
        li.setAttribute('data-key', item.key);

        var main = make('div', 'mxch-unanswered-main');
        var body = make('div', 'mxch-unanswered-body');

        var question = make('p', 'mxch-unanswered-question', item.question);
        question.dir = 'auto';
        question.id = 'mxch-unanswered-q-' + item.key;
        body.appendChild(question);

        var why = make('p', 'mxch-unanswered-why');
        if (item.reasons.indexOf('no_match') !== -1) {
            why.appendChild(make('span', 'mxch-badge mxch-badge-warning', item.restricted ? t.restricted : t.noMatch));
        }
        if (item.reasons.indexOf('rated_down') !== -1) {
            why.appendChild(make('span', 'mxch-badge mxch-badge-error', t.ratedDown));
        }
        if (item.short) {
            why.appendChild(make('span', 'mxch-badge', t.shortMessage));
        }
        why.appendChild(make('span', 'mxch-unanswered-why-text', item.why));
        body.appendChild(why);

        if (item.again) {
            body.appendChild(make('p', 'mxch-unanswered-again', fill(t.again, item.marked)));
        }
        if (item.feedback) {
            var feedback = make('p', 'mxch-unanswered-feedback');
            feedback.appendChild(make('span', 'mxch-unanswered-label', t.feedback));
            var said = make('q', '', item.feedback);
            said.dir = 'auto';
            feedback.appendChild(document.createTextNode(' '));
            feedback.appendChild(said);
            body.appendChild(feedback);
        }

        var meta = make('div', 'mxch-unanswered-meta');
        if (item.chats > 1) {
            meta.appendChild(make('span', 'mxch-unanswered-chats', fill(t.chats, item.chats)));
        }
        var when = make('span', '', fill(item.chats > 1 ? t.lastAsked : t.asked, item.when));
        when.title = item.when_full;
        meta.appendChild(when);
        if (item.bot_name) {
            meta.appendChild(make('span', '', item.bot_name));
        }
        if (item.source) {
            var source = make('span', 'mxch-unanswered-source');
            source.appendChild(document.createTextNode(t.closest + ' '));
            if (/^https?:\/\//i.test(item.source.url)) {
                var link = make('a', '', item.source.label);
                link.href = item.source.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                source.appendChild(link);
            } else {
                source.appendChild(document.createTextNode(item.source.label));
            }
            meta.appendChild(source);
        }
        if (item.status !== 'open' && item.marked) {
            meta.appendChild(make('span', '', fill(item.status === 'answered' ? t.answeredOn : t.dismissedOn, item.marked)));
        }
        body.appendChild(meta);
        main.appendChild(body);

        var actions = make('div', 'mxch-unanswered-actions');
        if (canWrite && item.status !== 'answered') {
            var add = button('mxch-btn mxch-btn-secondary mxch-btn-sm mxch-unanswered-add', t.addAnswer);
            add.setAttribute('aria-expanded', 'false');
            add.setAttribute('aria-describedby', question.id);
            add.addEventListener('click', function () { togglePanel(li, item, add); });
            actions.appendChild(add);
        }
        var view = button('mxch-btn mxch-btn-ghost mxch-btn-sm', t.viewChat);
        view.setAttribute('aria-describedby', question.id);
        view.addEventListener('click', function () {
            document.dispatchEvent(new CustomEvent('mxch:open-chat', { detail: { session: item.session, message: item.message_id } }));
        });
        actions.appendChild(view);
        if (canWrite) {
            var set = button('mxch-btn mxch-btn-ghost mxch-btn-sm', item.status === 'open' ? t.dismiss : t.restore);
            set.setAttribute('aria-describedby', question.id);
            set.addEventListener('click', function () { mark(li, item, item.status === 'open' ? 'dismissed' : 'open', set); });
            actions.appendChild(set);
        }
        main.appendChild(actions);
        li.appendChild(main);

        return li;
    }

    // ----- dismiss and put back --------------------------------------------------------------

    function mark(li, item, to, from) {
        from.disabled = true;
        var data = filters();
        data.key = item.key;
        data.to = to;
        post('set', data, true).then(function (result) {
            showCounts(result.counts);
            showBadge(result.badge);
            // An answered question that was put back has no undo: its answer stays in Knowledge.
            settle(li, to === 'dismissed' ? t.dismissed : t.restored, item.status === 'answered' ? null : {
                label: t.undo,
                run: function (undo) { undoMark(item, undo); }
            });
        }, function (error) {
            from.disabled = false;
            rowError(li, error.message || t.failed);
        });
    }

    function undoMark(item, undo) {
        var line = undo.parentNode;
        undo.disabled = true;
        var data = filters();
        data.key = item.key;
        data.to = item.status === 'dismissed' ? 'dismissed' : 'open';
        post('set', data, true).then(function (result) {
            showCounts(result.counts);
            showBadge(result.badge);
            var back = row(item);
            line.parentNode.replaceChild(back, line);
            var first = back.querySelector('button');
            if (first) {
                first.focus();
            }
        }, function (error) {
            undo.disabled = false;
            rowError(line, error.message || t.failed);
        });
    }

    /** A handled question becomes one quiet line, so the rows below do not jump. */
    function settle(li, text, action, link) {
        if (state.open && state.open.li === li) {
            state.open = null;
        }
        delete state.drafts[li.getAttribute('data-key')];
        var title = li.querySelector('.mxch-unanswered-question');
        var line = make('li', 'mxch-unanswered-row is-settled');
        line.setAttribute('data-key', li.getAttribute('data-key'));
        line.appendChild(icon('done', 18, 'mxch-unanswered-settled-icon'));
        var words = make('p', 'mxch-unanswered-settled');
        words.appendChild(make('span', 'mxch-unanswered-settled-text', text));
        var name = make('span', 'mxch-unanswered-settled-question', title ? title.textContent : '');
        name.dir = 'auto';
        words.appendChild(name);
        line.appendChild(words);
        if (action) {
            var undo = button('mxch-btn mxch-btn-ghost mxch-btn-sm', action.label);
            undo.addEventListener('click', function () { action.run(undo); });
            line.appendChild(undo);
        }
        if (link) {
            var a = make('a', 'mxch-btn mxch-btn-ghost mxch-btn-sm', link.label);
            a.href = link.url;
            line.appendChild(a);
        }
        var next = li.nextElementSibling;
        li.parentNode.replaceChild(line, li);
        say(text);

        // On to the next question; the next page when this one is done.
        while (next && next.classList.contains('is-settled')) {
            next = next.nextElementSibling;
        }
        var target = next && next.querySelector('.mxch-unanswered-add, .mxch-unanswered-actions button');
        if (!target) {
            // The last question here: stay on this line (its Undo, if it has one) rather than lose the place.
            target = line.querySelector('button, a');
            if (!target) {
                line.tabIndex = -1;
                target = line;
            }
        }
        target.focus();
        if (!els.list.querySelector('.mxch-unanswered-row:not(.is-settled)')) {
            // Then the next page, unless someone is over this line or on its Undo with the keyboard.
            var moveOn = function () {
                if (!line.parentNode || els.list.querySelector('.mxch-unanswered-row:not(.is-settled)')) {
                    return;
                }
                if (matches(line, ':hover') || (document.activeElement !== line && line.contains(document.activeElement) && matches(document.activeElement, ':focus-visible'))) {
                    window.setTimeout(moveOn, 2500);
                    return;
                }
                load(false);
            };
            window.setTimeout(moveOn, 2500);
        }
    }

    function rowError(li, text) {
        var old = li.querySelector('.mxch-unanswered-row-error');
        if (old) {
            old.parentNode.removeChild(old);
        }
        var box = notice('error', text);
        box.className += ' mxch-unanswered-row-error';
        box.setAttribute('role', 'alert');
        li.appendChild(box);
    }

    // ----- the answer panel ------------------------------------------------------------------

    function togglePanel(li, item, opener) {
        var isOpen = state.open && state.open.li === li;
        closePanel();
        if (!isOpen) {
            openPanel(li, item, opener);
        } else {
            opener.focus();
        }
    }

    function closePanel() {
        if (!state.open) {
            return;
        }
        var open = state.open;
        state.open = null;
        open.li.classList.remove('is-open');
        open.opener.setAttribute('aria-expanded', 'false');
        if (open.panel.parentNode) {
            open.panel.parentNode.removeChild(open.panel);
        }
        if (state.stale) {
            load(true);
        }
    }

    function field(label, id, control, help) {
        var box = make('div', 'mxch-field');
        var name = make('label', 'mxch-field-label', label);
        name.htmlFor = id;
        control.id = id;
        box.appendChild(name);
        box.appendChild(control);
        if (help) {
            var text = make('p', 'mxch-field-description', help);
            text.id = id + '-help';
            control.setAttribute('aria-describedby', text.id);
            box.appendChild(text);
        }
        return box;
    }

    function openPanel(li, item, opener) {
        var id = 'mxch-unanswered-' + item.key;
        var draft = state.drafts[item.key] || { question: item.suggested, answer: '', bot: item.bot };
        var panel = make('div', 'mxch-unanswered-panel');

        // The visitor's own words, whole and only to read, beside what will be saved.
        var context = make('div', 'mxch-unanswered-context');
        context.appendChild(make('span', 'mxch-unanswered-label', t.original));
        var original = make('p', 'mxch-unanswered-original', item.original);
        original.dir = 'auto';
        context.appendChild(original);
        panel.appendChild(context);

        if (item.reply) {
            context.appendChild(make('span', 'mxch-unanswered-label', t.replied));
            var said = make('p', 'mxch-unanswered-reply', item.reply);
            said.dir = 'auto';
            context.appendChild(said);
            if (item.reply_id) {
                var details = button('mxch-btn mxch-btn-secondary mxch-btn-sm', t.matchDetails);
                details.addEventListener('click', function () {
                    document.dispatchEvent(new CustomEvent('mxch:open-context', { detail: { message: item.reply_id } }));
                });
                context.appendChild(details);
            }
        }

        var form = make('form', 'mxch-unanswered-form');
        form.noValidate = true;

        // As tall as its text, so no part of what is saved is out of sight.
        var question = document.createElement('textarea');
        question.className = 'mxch-textarea mxch-unanswered-question-field';
        question.rows = 2;
        question.maxLength = 1000;
        question.dir = 'auto';
        question.value = draft.question;
        form.appendChild(field(t.questionLabel, id + '-question', question, t.questionHelp));

        function showWhole() {
            question.style.height = 'auto';
            question.style.height = (question.scrollHeight + question.offsetHeight - question.clientHeight) + 'px';
        }

        var answer = document.createElement('textarea');
        answer.className = 'mxch-textarea';
        answer.rows = 5;
        answer.dir = 'auto';
        answer.placeholder = t.answerHint;
        answer.value = draft.answer;
        form.appendChild(field(t.answerLabel, id + '-answer', answer));

        var bots = cfg.bots || [];
        var bot = null;
        if (bots.length > 1) {
            bot = document.createElement('select');
            bot.className = 'mxch-select';
            bots.forEach(function (choice) {
                var option = make('option', '', choice.name);
                option.value = choice.id;
                bot.appendChild(option);
            });
            bot.value = draft.bot || 'default';
            if (bot.selectedIndex < 0) {
                bot.value = 'default';
            }
            form.appendChild(field(t.botLabel, id + '-bot', bot, item.bot === '' ? t.botUnknown : ''));
        }

        var hint = make('p', 'mxch-field-description mxch-unanswered-hint');
        form.appendChild(hint);
        var warning = notice('warning', t.vectorNote);
        warning.hidden = true;
        form.appendChild(warning);

        function explainBot() {
            var chosen = bots.filter(function (choice) { return choice.id === (bot ? bot.value : 'default'); })[0] || bots[0] || {};
            hint.textContent = chosen.shared ? t.saveHint + ' ' + t.botShared : t.saveHint;
            warning.hidden = !chosen.vector;
        }
        explainBot();

        var error = make('div', 'mxch-notice mxch-notice-error mxch-unanswered-form-error');
        error.setAttribute('role', 'alert');
        error.hidden = true;
        form.appendChild(error);

        var foot = make('div', 'mxch-unanswered-form-actions');
        var save = make('button', 'mxch-btn mxch-btn-primary mxch-btn-sm', t.save);
        save.type = 'submit';
        var cancel = button('mxch-btn mxch-btn-ghost mxch-btn-sm', t.cancel);
        foot.appendChild(save);
        foot.appendChild(cancel);
        form.appendChild(foot);
        panel.appendChild(form);
        li.appendChild(panel);
        li.classList.add('is-open');
        opener.setAttribute('aria-expanded', 'true');
        state.open = { li: li, panel: panel, opener: opener, fit: showWhole };

        function remember() {
            state.drafts[item.key] = { question: question.value, answer: answer.value, bot: bot ? bot.value : 'default' };
        }
        question.addEventListener('input', function () { remember(); showWhole(); });
        answer.addEventListener('input', remember);
        showWhole();
        if (bot) {
            bot.addEventListener('change', function () { remember(); explainBot(); });
        }

        function fail(text, where) {
            error.hidden = false;
            error.textContent = '';
            error.appendChild(icon('alert', 18, 'mxch-notice-icon'));
            error.appendChild(make('div', 'mxch-notice-body', text));
            if (where) {
                where.focus();
            }
        }

        function lock(busy) {
            [question, answer, save, cancel].concat(bot ? [bot] : []).forEach(function (el) { el.disabled = busy; });
            save.textContent = busy ? t.saving : t.save;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (save.disabled) {
                return;
            }
            if (question.value.trim() === '') {
                fail(t.writeQuestion, question);
                return;
            }
            if (answer.value.trim() === '') {
                fail(t.writeAnswer, answer);
                return;
            }
            error.hidden = true;
            lock(true);
            var data = filters();
            data.key = item.key;
            data.question = question.value;
            data.answer = answer.value;
            data.bot = bot ? bot.value : 'default';
            post('answer', data, true).then(function (result) {
                showCounts(result.counts);
                showBadge(result.badge);
                settle(li, t.saved, null, cfg.knowledge ? { label: t.openKnowledge, url: cfg.knowledge } : null);
            }, function (problem) {
                lock(false);
                var where = { question: question, answer: answer, bot: bot }[problem.field];
                fail(problem.message || (problem.lost ? t.saveFailed : t.failed), where || null);
            });
        });

        // Ctrl or Command with Enter saves; Escape closes and keeps what was typed.
        form.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                save.click();
            } else if (event.key === 'Escape' && !save.disabled) {
                event.stopPropagation();
                closePanel();
                opener.focus();
            }
        });
        cancel.addEventListener('click', function () {
            delete state.drafts[item.key];
            closePanel();
            opener.focus();
        });

        answer.focus();
    }

    // ----- reading the rest of the window ----------------------------------------------------

    /**
     * Asks for the next part until the window is read. A request that gets no further, or fails, ends
     * it: the position is remembered, so neither the list's own refresh nor a click on the section
     * starts again from there. Only Try again does, or a position that has moved on by itself.
     */
    function keepReading(scan) {
        if (state.scanning || !scan || scan.done || !root.classList.contains('active')) {
            return;
        }
        if (state.stoppedAt !== null && scan.at === state.stoppedAt) {
            showProgress(scan);
            return;
        }
        state.stoppedAt = null;
        state.scanning = true;
        var fresh = 0;
        var latest = scan;

        function stop() {
            state.scanning = false;
            state.stoppedAt = latest.at;
            showProgress(latest);
            say(els.progressText.textContent);
            if (fresh > 0) {
                refreshQuietly();
            } else if (!els.list.querySelector('.mxch-unanswered-row')) {
                drawEmpty(latest, state.counts); // it said the reading was under way
            }
        }

        function step() {
            if (!root.classList.contains('active')) {
                state.scanning = false;
                return;
            }
            post('scan', {}).then(function (data) {
                var moved = data.scan.at !== latest.at;
                latest = data.scan;
                showBadge(data.badge);
                if (data.scan.done) {
                    state.scanning = false;
                    showProgress(data.scan);
                    refreshQuietly();
                    return;
                }
                if (!moved) {
                    stop();
                    return;
                }
                showProgress(data.scan);
                fresh++;
                if (fresh >= 4) {
                    fresh = 0;
                    refreshQuietly();
                }
                step();
            }, stop);
        }
        step();
    }

    els.resume.addEventListener('click', function () {
        state.stoppedAt = null;
        showProgress(state.scan);
        if (!els.list.querySelector('.mxch-unanswered-row')) {
            drawEmpty(state.scan, state.counts);
        }
        els.progressText.focus(); // the button is gone now
        keepReading(state.scan);
    });

    /** Never redraw under someone who is writing an answer or has just handled a row. */
    function refreshQuietly() {
        if (state.open || els.list.querySelector('.is-settled')) {
            state.stale = true;
            return;
        }
        load(true);
    }

    // ----- wiring ----------------------------------------------------------------------------

    function reload() {
        state.page = 1;
        load(false);
    }

    Array.prototype.forEach.call(els.tabs, function (tab) {
        tab.addEventListener('click', function () {
            state.status = tab.getAttribute('data-status');
            Array.prototype.forEach.call(els.tabs, function (other) {
                var on = other === tab;
                other.classList.toggle('is-active', on);
                other.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            els.list.textContent = '';
            reload();
        });
    });

    window.addEventListener('resize', function () {
        if (state.open) {
            state.open.fit();
        }
    });

    var typing = null;
    els.search.addEventListener('input', function () {
        window.clearTimeout(typing);
        typing = window.setTimeout(reload, 300);
    });
    [els.reason, els.bot, els.days, els.short].forEach(function (control) {
        if (control) {
            control.addEventListener('change', reload);
        }
    });

    // The page's own script switches sections; the list loads when this one is first shown.
    Array.prototype.forEach.call(document.querySelectorAll('[data-target="unanswered"]'), function (link) {
        link.addEventListener('click', function () {
            window.setTimeout(function () {
                if (!state.loaded || (state.stale && !state.open)) {
                    load(false);
                } else {
                    keepReading(state.scan);
                }
            }, 0);
        });
    });

    // A chat deleted in All Chats takes its questions with it.
    document.addEventListener('mxch:chats-deleted', function () {
        state.stale = true;
        if (state.loaded && root.classList.contains('active')) {
            load(true);
        } else {
            lightCount();
        }
    });

    function lightCount() {
        post('scan', { light: '1' }).then(function (data) { showBadge(data.badge); }, function () {});
    }

    if (window.location.hash === '#unanswered') {
        var nav = document.querySelector('.mxch-nav-link[data-target="unanswered"]');
        if (nav) {
            window.setTimeout(function () { nav.click(); }, 0);
        }
    } else {
        lightCount();
    }
}());
