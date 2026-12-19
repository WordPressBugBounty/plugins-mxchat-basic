/**
 * MxChat setup wizard.
 *
 * Four steps beside a live preview of the real chatbot, then a finish screen:
 *   1. Connect      POST mxchat_onboarding_save_step which=connect
 *   2. Teach        POST mxchat_process_selected_content, one page per request
 *   3. Personality  POST mxchat_onboarding_save_step which=behavior
 *   4. Go live      POST mxchat_onboarding_save_step which=golive
 *
 * Reads window.MxChatOnboardingWizard (printed by admin-onboarding-page.php).
 * No dependencies; the chatbot in the preview brings its own script.
 */
(function () {
    'use strict';

    var W = window.MxChatOnboardingWizard;
    if (!W || typeof W !== 'object') return;
    var root = document.getElementById('mxch-onboarding-wizard');
    if (!root) return;

    var S = W.strings || {};
    var FINISH = 5;

    function q(sel, ctx) { return (ctx || root).querySelector(sel); }
    function qa(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }
    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(str || '')
            .replace(/%(\d+)\$[sd]/g, function (m, n) { return args[parseInt(n, 10) - 1]; })
            .replace(/%[sd]/g, function () { return args[i++]; });
    }

    function post(action, data, nonce) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', nonce || W.nonce);
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (v === undefined || v === null) return;
            if (Array.isArray(v)) {
                v.forEach(function (item) { body.append(k + '[]', item); });
            } else {
                body.append(k, v);
            }
        });
        return fetch(W.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (r) {
            return r.json().catch(function () { return null; });
        }).catch(function () { return null; });
    }

    function messageOf(json) {
        if (!json) return S.saveError;
        var d = json.data;
        if (typeof d === 'string' && d) return d;
        if (d && typeof d.message === 'string' && d.message) return d.message;
        return S.saveError;
    }

    function setError(name, text) {
        var el = q('[data-ob-error="' + name + '"]');
        if (!el) return;
        el.textContent = text || '';
        el.hidden = !text;
    }

    function setBusy(btn, busy, label) {
        if (!btn) return;
        var text = q('[data-ob-btntext]', btn);
        if (busy) {
            btn.dataset.obLabel = text ? text.textContent : '';
            btn.disabled = true;
            btn.classList.add('is-busy');
            if (text && label) text.textContent = label;
        } else {
            btn.disabled = false;
            btn.classList.remove('is-busy');
            if (text && btn.dataset.obLabel !== undefined) text.textContent = btn.dataset.obLabel;
        }
    }

    // ------------------------------------------------------------------
    // State and step navigation
    // ------------------------------------------------------------------
    var state = {
        step: W.initialStep || 1,
        progress: Object.assign({}, W.progress || {}),
        provider: W.provider || '',
        replaceKey: false,
        forceEmbed: '',
        importing: false,
        learnedTitles: []
    };

    function stepDone(n) {
        var p = state.progress;
        if (n === 1) return !!(p.chat_model && p.embedding_model && W.chatReady);
        if (n === 2) return !!p.knowledge_base;
        if (n === 3) return !!p.behavior;
        if (n === 4) return !!p.go_live;
        return false;
    }

    function firstOpenStep() {
        for (var n = 1; n <= 4; n++) {
            if (!stepDone(n)) return n;
        }
        return FINISH;
    }

    function renderSteps() {
        var reach = firstOpenStep();
        qa('[data-ob-goto]').forEach(function (btn) {
            var n = parseInt(btn.getAttribute('data-ob-goto'), 10);
            var current = (n === state.step);
            var done = stepDone(n) && !current;
            btn.disabled = state.importing || !(n <= reach) || current;
            btn.classList.toggle('is-done', done);
            btn.classList.toggle('is-current', current);
            if (current) btn.setAttribute('aria-current', 'step'); else btn.removeAttribute('aria-current');
        });
    }

    function show(step, opts) {
        state.step = step;
        root.setAttribute('data-step', String(step));
        qa('[data-ob-step]').forEach(function (sec) {
            sec.hidden = (parseInt(sec.getAttribute('data-ob-step'), 10) !== step);
        });
        var pro = q('[data-ob-pro]');
        if (pro) pro.hidden = (step !== FINISH);
        renderSteps();
        if (step === 1) renderProvider();
        if (step === 2) renderLearn();
        if (step === 4) renderDisplay();
        renderSuggestions();
        if (!opts || !opts.initial) {
            var title = q('[data-ob-step="' + step + '"] .mxch-ob-title');
            if (title) title.focus({ preventScroll: true });
            var top = root.getBoundingClientRect().top;
            if (top < 0) window.scrollTo({ top: window.pageYOffset + top - 48, behavior: 'smooth' });
        }
    }

    qa('[data-ob-goto]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!btn.disabled) show(parseInt(btn.getAttribute('data-ob-goto'), 10));
        });
    });
    qa('[data-ob-back]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (state.step > 1) show(state.step - 1);
        });
    });

    var exitBtn = q('[data-ob-exit]');
    if (exitBtn) {
        exitBtn.addEventListener('click', function () {
            exitBtn.disabled = true;
            post('mxchat_dismiss_onboarding', {}, W.dismissNonce).then(function () {
                window.location.href = W.urls.settings;
            });
        });
    }

    // ------------------------------------------------------------------
    // Step 1: connect
    // ------------------------------------------------------------------
    var keyInput = q('#mxch-ob-key');
    var embedKeyInput = q('#mxch-ob-embed-key');
    var modelSelect = q('#mxch-ob-model');
    var connectBtn = q('[data-ob-connect]');

    function entry(slug) { return (W.catalog && W.catalog[slug]) || null; }

    function embedNeed() {
        var e = entry(state.provider);
        if (!e) return null;
        if (W.embedLocked) {
            var locked = W.embedProvider;
            if (!locked || locked === 'custom' || locked === state.provider) return null;
            return (entry(locked) && !entry(locked).hasKey) ? { locked: true, provider: locked } : null;
        }
        if (e.embeds) return null;
        if (W.embedProvider && entry(W.embedProvider) && entry(W.embedProvider).hasKey) return null;
        return { locked: false, provider: '' };
    }

    function chosenEmbedProvider() {
        var need = embedNeed();
        if (need && need.locked) return need.provider;
        var checked = q('input[name="mxch-ob-embed-provider"]:checked');
        return checked ? checked.value : '';
    }

    function renderEmbedKeyRow() {
        var slug = chosenEmbedProvider();
        var e = entry(slug);
        if (!e) return;
        q('[data-ob-embed-keylabel]').textContent = fmt(S.apiKeyLabel, e.label);
        var link = q('[data-ob-embed-getkey]');
        link.hidden = !e.keyUrl;
        if (e.keyUrl) link.href = e.keyUrl;
        q('[data-ob-embed-getkey-text]').textContent = fmt(S.getKey, e.label);
    }

    function renderProvider() {
        var e = entry(state.provider);
        if (!e) return;

        // Key row: saved keys show a quiet confirmation instead of the input.
        var saved = e.hasKey && !state.replaceKey;
        q('[data-ob-keylabel]').textContent = fmt(S.apiKeyLabel, e.label);
        q('[data-ob-keysaved]').hidden = !saved;
        q('[data-ob-keyinput]').hidden = saved;
        q('[data-ob-keysaved-text]').textContent = fmt(S.keySaved, e.label);
        var link = q('[data-ob-getkey]');
        link.hidden = saved || !e.keyUrl;
        if (e.keyUrl) link.href = e.keyUrl;
        q('[data-ob-getkey-text]').textContent = fmt(S.getKey, e.label);

        // Model list: the catalog keeps each provider's recommended model first.
        var ids = Object.keys(e.chatModels || {});
        var keep = (modelSelect.dataset.obProvider === state.provider) ? modelSelect.value : W.model;
        modelSelect.innerHTML = '';
        ids.forEach(function (id, i) {
            var opt = document.createElement('option');
            opt.value = id;
            opt.textContent = (i === 0) ? e.chatModels[id] + ' (' + S.recommended + ')' : e.chatModels[id];
            modelSelect.appendChild(opt);
        });
        modelSelect.value = (keep && e.chatModels[keep]) ? keep : (ids[0] || '');
        modelSelect.dataset.obProvider = state.provider;

        // Second key, only when this provider cannot read pages itself.
        var need = embedNeed() || (state.forceEmbed ? { locked: !!W.embedLocked, provider: state.forceEmbed } : null);
        var block = q('[data-ob-embed]');
        block.hidden = !need;
        if (need) {
            q('[data-ob-embed-choices]').hidden = !!need.locked;
            q('[data-ob-embed-why]').textContent = need.locked
                ? fmt(S.needsLockedKey, (entry(need.provider) || {}).label || need.provider)
                : fmt(S.needsSecondKey, e.label);
            renderEmbedKeyRow();
        }

        var text = q('[data-ob-btntext]', connectBtn);
        if (text && !connectBtn.classList.contains('is-busy')) {
            text.textContent = (saved && !need) ? S.continue : S.connect;
        }
    }

    qa('input[name="mxch-ob-provider"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!radio.checked) return;
            state.provider = radio.value;
            state.replaceKey = false;
            state.forceEmbed = '';
            keyInput.value = '';
            setError('key', '');
            setError('embed_key', '');
            setError('connect', '');
            renderProvider();
        });
    });
    qa('input[name="mxch-ob-embed-provider"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            setError('embed_key', '');
            renderEmbedKeyRow();
        });
    });

    var replaceBtn = q('[data-ob-replacekey]');
    if (replaceBtn) {
        replaceBtn.addEventListener('click', function () {
            state.replaceKey = true;
            renderProvider();
            keyInput.focus();
        });
    }

    qa('[data-ob-reveal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-ob-reveal'));
            if (!input) return;
            var reveal = (input.type === 'password');
            input.type = reveal ? 'text' : 'password';
            btn.textContent = reveal ? S.hide : S.show;
            btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
        });
    });

    function connect() {
        var e = entry(state.provider);
        if (!e || connectBtn.disabled) return;
        setError('key', '');
        setError('embed_key', '');
        setError('connect', '');

        var keyVisible = !q('[data-ob-keyinput]').hidden;
        var key = keyVisible ? keyInput.value.trim() : '';
        if (keyVisible && !key) {
            setError('key', fmt(S.keyMissing, e.label));
            keyInput.focus();
            return;
        }
        var embedVisible = !q('[data-ob-embed]').hidden;
        var embedKey = embedVisible ? embedKeyInput.value.trim() : '';
        if (embedVisible && !embedKey) {
            var ee = entry(chosenEmbedProvider());
            setError('embed_key', fmt(S.keyMissing, ee ? ee.label : ''));
            embedKeyInput.focus();
            return;
        }

        setBusy(connectBtn, true, (key || embedKey) ? S.checking : S.saving);
        post('mxchat_onboarding_save_step', {
            which: 'connect',
            provider: state.provider,
            model: modelSelect.value,
            api_key: key,
            embed_provider: embedVisible ? chosenEmbedProvider() : '',
            embed_key: embedKey
        }).then(function (json) {
            setBusy(connectBtn, false);
            if (!json || !json.success) {
                var field = json && json.data && json.data.field;
                if (field === 'embed_key' || field === 'embed_provider') {
                    // The server needs a knowledge key the page did not ask for yet.
                    state.forceEmbed = (json.data.embed_provider || chosenEmbedProvider() || 'openai');
                    renderProvider();
                    setError('embed_key', messageOf(json));
                    embedKeyInput.focus();
                } else if (field === 'key') {
                    setError('key', messageOf(json));
                    keyInput.focus();
                } else {
                    setError('connect', messageOf(json));
                }
                return;
            }
            var d = json.data || {};
            e.hasKey = true;
            if (d.embedProvider && entry(d.embedProvider)) entry(d.embedProvider).hasKey = true;
            W.embedProvider = d.embedProvider || W.embedProvider;
            W.model = d.model || modelSelect.value;
            W.chatReady = true;
            state.progress = d.progress || state.progress;
            state.replaceKey = false;
            state.forceEmbed = '';
            keyInput.value = '';
            embedKeyInput.value = '';
            // The preview chatbot reads its model from this object.
            if (window.mxchatChat) window.mxchatChat.model = W.model;
            unlockPreview();
            show(2);
        });
    }
    if (connectBtn) connectBtn.addEventListener('click', connect);
    [keyInput, embedKeyInput].forEach(function (input) {
        if (!input) return;
        input.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') { ev.preventDefault(); connect(); }
        });
    });

    // ------------------------------------------------------------------
    // Step 2: teach
    // ------------------------------------------------------------------
    var learnBtn = q('[data-ob-learn]');
    var learnContinue = q('[data-ob-learn-continue]');
    var learnSkip = q('[data-ob-learn-skip]');

    function learnBoxes() { return qa('[data-ob-content] input[type="checkbox"]'); }
    function selectedBoxes() { return learnBoxes().filter(function (b) { return b.checked && !b.disabled; }); }

    function renderLearn() {
        if (!learnBtn) return;
        var n = selectedBoxes().length;
        var open = learnBoxes().filter(function (b) { return !b.disabled; }).length;
        var text = q('[data-ob-btntext]', learnBtn);
        if (!state.importing) {
            text.textContent = n === 0 ? S.teachNone : fmt(n === 1 ? S.teachOne : S.teachMany, n);
            learnBtn.disabled = (n === 0);
        }
        // Everything offered is already learned: nothing left but to continue.
        var allLearned = (open === 0 && learnBoxes().length > 0);
        learnBtn.hidden = allLearned || (!learnContinue.hidden && n === 0);
        if (allLearned) { learnContinue.hidden = false; learnSkip.hidden = true; }
        // Coming back to a finished step: the way on is "Continue", not "Skip".
        if (!state.importing) learnSkip.textContent = state.progress.knowledge_base ? S.continue : S.skip;
        qa('.mxch-ob-group').forEach(function (group) {
            var boxes = qa('input[type="checkbox"]', group).filter(function (b) { return !b.disabled; });
            var toggle = q('[data-ob-toggle-group]', group);
            if (!toggle) return;
            toggle.hidden = boxes.length === 0;
            var all = boxes.length > 0 && boxes.every(function (b) { return b.checked; });
            toggle.textContent = all ? toggle.getAttribute('data-ob-none') : toggle.getAttribute('data-ob-all');
            toggle.dataset.obMode = all ? 'none' : 'all';
        });
    }

    qa('[data-ob-toggle-group]').forEach(function (toggle) {
        toggle.addEventListener('click', function () {
            if (state.importing) return;
            var on = toggle.dataset.obMode !== 'none';
            qa('input[type="checkbox"]', toggle.closest('.mxch-ob-group')).forEach(function (b) {
                if (!b.disabled) b.checked = on;
            });
            renderLearn();
        });
    });
    learnBoxes().forEach(function (b) { b.addEventListener('change', renderLearn); });

    function finishLearn(ok, failed, total) {
        state.importing = false;
        root.classList.remove('is-importing');
        learnBoxes().forEach(function (b) { if (!b.closest('.is-learned')) b.disabled = false; });
        q('[data-ob-progress]').hidden = true;
        setBusy(learnBtn, false);
        if (ok > 0) {
            var done = q('[data-ob-learn-done]');
            done.textContent = fmt(ok === 1 ? S.learnedOne : S.learnedMany, ok) + (failed ? ' ' + fmt(S.learnSkipped, failed) : '');
            done.hidden = false;
            learnContinue.hidden = false;
            learnSkip.hidden = true;
            state.progress.knowledge_base = true;
            post('mxchat_onboarding_mark_step', { step: 'knowledge_base' });
            learnContinue.focus();
        } else {
            setError('learn', S.learnNone);
        }
        renderLearn();
        renderSteps();
        renderSuggestions();
    }

    function learn() {
        var boxes = selectedBoxes();
        if (!boxes.length || state.importing) return;
        state.importing = true;
        root.classList.add('is-importing');
        setError('learn', '');
        q('[data-ob-learn-done]').hidden = true;
        learnBoxes().forEach(function (b) { b.disabled = true; });
        setBusy(learnBtn, true, fmt(S.learning, 0, boxes.length));
        renderSteps();

        var bar = q('[data-ob-progress]');
        var fill = q('[data-ob-progress-fill]');
        var label = q('[data-ob-progress-text]');
        bar.hidden = false;
        fill.style.width = '0%';

        var ok = 0, failed = 0, i = 0;
        function next() {
            if (i >= boxes.length) { finishLearn(ok, failed, boxes.length); return; }
            var box = boxes[i];
            var row = box.closest('[data-ob-row]');
            var rowState = q('[data-ob-rowstate]', row);
            row.classList.add('is-reading');
            label.textContent = fmt(S.learning, i + 1, boxes.length) + ': ' + box.getAttribute('data-ob-title');
            q('[data-ob-btntext]', learnBtn).textContent = fmt(S.learning, i + 1, boxes.length);
            post('mxchat_process_selected_content', { post_ids: [box.value], bot_id: 'default' }, W.importNonce).then(function (json) {
                row.classList.remove('is-reading');
                var skipped = !json || !json.success || (json.data && json.data.skipped);
                if (skipped) {
                    failed++;
                    row.classList.add('is-skipped');
                    var why = (json && json.data && (json.data.reason || json.data.message)) || (json && typeof json.data === 'string' ? json.data : '');
                    rowState.textContent = S.rowSkipped;
                    if (why) rowState.title = why;
                } else {
                    ok++;
                    row.classList.remove('is-skipped');
                    row.classList.add('is-learned');
                    rowState.textContent = S.rowLearned;
                    rowState.removeAttribute('title');
                    box.checked = false;
                    state.learnedTitles.push(box.getAttribute('data-ob-title'));
                }
                i++;
                fill.style.width = Math.round((i / boxes.length) * 100) + '%';
                next();
            });
        }
        next();
    }
    if (learnBtn) learnBtn.addEventListener('click', learn);
    if (learnContinue) learnContinue.addEventListener('click', function () { show(3); });
    if (learnSkip) {
        learnSkip.addEventListener('click', function () {
            if (state.importing) return;
            state.progress.knowledge_base = true;
            post('mxchat_onboarding_mark_step', { step: 'knowledge_base' });
            show(3);
        });
    }

    // ------------------------------------------------------------------
    // Step 3: personality
    // ------------------------------------------------------------------
    var introInput = q('#mxch-ob-intro');
    var instructions = q('#mxch-ob-instructions');
    var behaviorBtn = q('[data-ob-behavior]');
    var introTouched = false;

    function previewIntro() {
        var bubble = document.querySelector('[data-ob-chat] .mxchat-intro-message > div');
        if (bubble && introInput && introInput.value.trim()) bubble.textContent = introInput.value.trim();
    }
    if (introInput) {
        introInput.addEventListener('input', function () { introTouched = true; previewIntro(); });
    }

    qa('input[name="mxch-ob-role"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!radio.checked) return;
            if (radio.value === 'custom') {
                instructions.focus();
                instructions.select();
            } else if (W.presets && W.presets[radio.value]) {
                instructions.value = W.presets[radio.value];
            }
        });
    });
    if (instructions) {
        instructions.addEventListener('input', function () {
            var checked = q('input[name="mxch-ob-role"]:checked');
            if (checked && checked.value !== 'custom' && W.presets[checked.value] !== instructions.value) {
                var custom = q('input[name="mxch-ob-role"][value="custom"]');
                if (custom) custom.checked = true;
            }
        });
    }

    if (behaviorBtn) {
        behaviorBtn.addEventListener('click', function () {
            setError('behavior', '');
            setBusy(behaviorBtn, true, S.saving);
            post('mxchat_onboarding_save_step', {
                which: 'behavior',
                system_prompt_instructions: instructions.value,
                intro_message: introInput.value
            }).then(function (json) {
                setBusy(behaviorBtn, false);
                if (!json || !json.success) { setError('behavior', messageOf(json)); return; }
                state.progress = (json.data && json.data.progress) || state.progress;
                previewIntro();
                show(4);
            });
        });
    }

    // ------------------------------------------------------------------
    // Step 4: go live
    // ------------------------------------------------------------------
    var goLiveBtn = q('[data-ob-golive]');

    function displayChoice() {
        var checked = q('input[name="mxch-ob-display"]:checked');
        return checked ? checked.value : 'everywhere';
    }
    function renderDisplay() {
        var manual = (displayChoice() === 'manual');
        q('[data-ob-shortcodes]').hidden = !manual;
        var text = q('[data-ob-btntext]', goLiveBtn);
        if (text && !goLiveBtn.classList.contains('is-busy')) text.textContent = manual ? S.finish : S.goLive;
    }
    qa('input[name="mxch-ob-display"]').forEach(function (radio) { radio.addEventListener('change', renderDisplay); });

    qa('[data-ob-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var code = btn.getAttribute('data-ob-copy');
            var label = q('[data-ob-copytext]', btn);
            function done() {
                label.textContent = S.copied;
                setTimeout(function () { label.textContent = S.copy; }, 1600);
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(done, function () {});
            } else {
                var ta = document.createElement('textarea');
                ta.value = code;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); done(); } catch (err) {}
                document.body.removeChild(ta);
            }
        });
    });

    if (goLiveBtn) {
        goLiveBtn.addEventListener('click', function () {
            var showOnSite = (displayChoice() === 'everywhere');
            setError('golive', '');
            setBusy(goLiveBtn, true, S.saving);
            post('mxchat_onboarding_save_step', { which: 'golive', show: showOnSite ? '1' : '0' }).then(function (json) {
                setBusy(goLiveBtn, false);
                if (!json || !json.success) { setError('golive', messageOf(json)); return; }
                state.progress = (json.data && json.data.progress) || state.progress;
                q('[data-ob-finish-title]').textContent = showOnSite ? S.liveTitle : S.readyTitle;
                q('[data-ob-finish-lede]').textContent = showOnSite ? S.liveLede : S.readyLede;
                show(FINISH);
            });
        });
    }

    // ------------------------------------------------------------------
    // Live preview
    // ------------------------------------------------------------------
    var preview = q('[data-ob-preview]');

    function unlockPreview() {
        if (!preview) return;
        preview.setAttribute('data-state', 'live');
        var chat = q('[data-ob-chat]');
        if (chat) chat.removeAttribute('inert');
        q('[data-ob-preview-title]').textContent = S.previewLive;
    }

    function ask(question) {
        var input = document.querySelector('[data-ob-chat] textarea.chat-input, [data-ob-chat] .chat-input');
        var send = document.querySelector('[data-ob-chat] .send-button');
        if (!input || !send) return;
        input.value = question;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        send.click();
    }

    function renderSuggestions() {
        var wrap = q('[data-ob-suggest]');
        var chips = q('[data-ob-suggest-chips]');
        if (!wrap || !chips) return;
        var live = preview && preview.getAttribute('data-state') === 'live';
        if (!live) { wrap.hidden = true; return; }
        var questions = state.learnedTitles.slice(0, 2).map(function (t) { return fmt(S.askAbout, t); });
        questions.push(S.askGeneric1);
        if (questions.length < 3) questions.push(S.askGeneric2);
        chips.innerHTML = '';
        questions.forEach(function (text) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'mxch-ob-chip';
            b.textContent = text;
            b.addEventListener('click', function () { ask(text); });
            chips.appendChild(b);
        });
        wrap.hidden = false;
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------
    qa('[data-ob-toggle-group]').forEach(function (toggle) {
        toggle.setAttribute('data-ob-all', S.selectAll);
        toggle.setAttribute('data-ob-none', S.selectNone);
    });
    if (introInput && !W.progress.behavior) previewIntro();
    state.learnedTitles = qa('.mxch-ob-row.is-learned input[type="checkbox"]').slice(0, 2).map(function (b) { return b.getAttribute('data-ob-title'); });
    show(state.step, { initial: true });
})();
