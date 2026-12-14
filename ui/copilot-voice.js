/*
 * Ops Copilot drawer voice: free browser speech around the existing Copilot.
 * Listening uses the browser's own speech recognition (Chrome, Edge); replies are read with the browser's own voice.
 * Nothing here can confirm, execute or roll back: those stay buttons in ui/copilot.js, and the mic only writes the chat box.
 * The mic runs only after a click and stops on silence, on a second click, on typing, or when the drawer closes.
 */
(function () {
    'use strict';
    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    var synth = window.speechSynthesis;

    // What is read aloud: the reply's plain words. Code blocks and tables are skipped; cards get one line.
    function speechText(payload) {
        var out = [];
        String((payload && (payload.reply || payload.error)) || '').replace(/```[\s\S]*?(```|$)/g, '\n').split(/\r?\n/).forEach(function (line) {
            if (/^\s*\|/.test(line)) return; // table row
            line = line.replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
                .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
                .replace(/https?:\/\/\S+/g, ' ')
                .replace(/`([^`]*)`/g, '$1')
                .replace(/^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+/, '')
                .replace(/\*\*|__|~~|\*/g, '')
                .replace(/<[^>]+>/g, ' ')
                .replace(/\s+/g, ' ').trim();
            // A heading or list item without a full stop would run into the next line when spoken.
            if (line) out.push(/[.!?:;,]$/.test(line) ? line : line + '.');
        });
        var text = out.join(' ');
        var cards = ((payload && payload.result_cards) || []).length + ((payload && payload.action_cards) || []).length;
        if (cards) text += (text ? ' ' : '') + "I've put the details on screen.";
        return text;
    }

    // Chrome stops a single utterance after about 15 seconds: speak sentence by sentence, long ones split at commas.
    function sentences(text) {
        var out = [];
        (text.match(/[^.!?]+[.!?]*\s*/g) || []).forEach(function (s) {
            s = s.trim();
            while (s.length > 200) {
                var cut = s.lastIndexOf(',', 200); if (cut < 60) cut = s.lastIndexOf(' ', 200); if (cut < 60) cut = 200;
                out.push(s.slice(0, cut + 1).trim()); s = s.slice(cut + 1).trim();
            }
            if (s) out.push(s);
        });
        return out;
    }

    function langOf(v) { return String(v.lang || '').replace('_', '-'); }
    function sameBase(a, b) { return a.toLowerCase().split('-')[0] === b.toLowerCase().split('-')[0]; }

    // Voices for a language: the exact region first, then the same language from other regions.
    function voicesFor(lang) {
        var voices = (synth && synth.getVoices()) || [], want = lang.toLowerCase();
        var exact = voices.filter(function (v) { return langOf(v).toLowerCase() === want; });
        return exact.concat(voices.filter(function (v) { return exact.indexOf(v) < 0 && sameBase(langOf(v), lang); }));
    }

    function pickVoice(lang, uri) {
        if (!synth) return null;
        var list = voicesFor(lang), chosen = list.filter(function (v) { return v.voiceURI === uri; });
        return chosen[0] || list[0] || null;
    }

    // Browsers do not say whether a voice is female or male; most voice names give it away.
    // shortcut: a name list, so new or unknown voices land under "Other voices" until added here.
    var FEMALE = /female|zira|aria|jenny|heera|neerja|swara|kalpana|hazel|susan|libby|sonia|natasha|clara|catherine|linda|eva\b|helena|hortense|julie|elsa|katja|hedda|laura|sabina|paulina|irina|samantha|karen|moira|tessa|veena|victoria|allison|ava\b|kate\b|serena|fiona|lekha|amelie|alice|monica|sara\b|kyoko|nanami|yuna|xiaoxiao|zuzana|nora\b|ellen|melina|ioana|joana|luciana|damayanti|kanya|milena|emma|michelle|ana\b|aditi|raveena|priya|shruti|pallavi|sapna/i;
    var MALE = /\bmale\b|david|mark\b|guy\b|ravi\b|prabhat|hemant|madhur|george|ryan|james|richard|sean\b|stefan|paul\b|pablo|raul|claude|daniel|alex\b|fred\b|rishi|thomas|oliver|arthur|aaron|jorge|diego|juan\b|luca\b|xander|yuri\b|ivan\b|carlos|nicolas|tom\b|gordon|reed\b|eddy|christopher|eric\b|roger|steffan|brian|andrew|william|kunal|valluvar|mohan/i;
    function gender(v) { var n = String(v.name || ''); return FEMALE.test(n) ? 'female' : (MALE.test(n) ? 'male' : ''); }

    function langName(code) {
        try { return new Intl.DisplayNames([navigator.language || 'en'], { type: 'language' }).of(code) + ' (' + code + ')'; } catch (e) { return code; }
    }

    var ERRORS = {
        'not-allowed': 'The microphone is blocked for this site. Click the lock or mic icon in the address bar, set Microphone to Allow, then press the mic again.',
        'service-not-allowed': 'The microphone is blocked for this site. Click the lock or mic icon in the address bar, set Microphone to Allow, then press the mic again.',
        'no-speech': "I didn't hear anything. Press the mic and speak again.",
        'audio-capture': 'No microphone was found. Plug one in or check your computer\'s sound settings, then press the mic again.',
        'network': 'Voice needs the internet to turn speech into text and could not reach it. Check the connection and try again, or type instead.',
        'language-not-supported': 'Your browser cannot listen in this language. Pick another language under Voice settings (the sliders button at the top), or type instead.'
    };

    function attach(o) {
        var get = function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } };
        var put = function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } };
        var readAloud = get(o.storageKey) === '1';
        // Chosen language (listening and speaking) and voice, per admin and browser. Empty = the browser's own.
        var prefs = {};
        try { prefs = JSON.parse(get(o.prefsKey) || '{}') || {}; } catch (e) { prefs = {}; }
        var lang = prefs.lang || navigator.language || 'en-IN';
        var recog = null, takenOver = false, failed = false, heard = '', base = '', voiceTurn = false, speaking = 0, meter = null;
        if (synth) synth.getVoices(); // Chrome loads its voice list on first ask

        function state(s) { o.drawer.setAttribute('data-sdv-voice', s); if (s !== 'listening') stopMeter(); }

        // The orb swells with the voice. The level comes from a second, read-only look at the microphone the
        // person just allowed; it is closed the moment listening ends. Without it the orb still pulses.
        function level(x) { if (o.orb) o.orb.style.setProperty('--sdv-level', Math.max(0, Math.min(1, x)).toFixed(3)); }
        function startMeter() {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!o.orb || !Ctx || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return;
            var m = meter = { stream: null, ctx: null, raf: 0 };
            navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
                if (meter !== m) { stream.getTracks().forEach(function (t) { t.stop(); }); return; }
                m.stream = stream; m.ctx = new Ctx();
                var an = m.ctx.createAnalyser(); an.fftSize = 512;
                m.ctx.createMediaStreamSource(stream).connect(an);
                var buf = new Uint8Array(an.fftSize);
                (function tick() {
                    an.getByteTimeDomainData(buf);
                    var sum = 0; for (var i = 0; i < buf.length; i++) { var d = (buf[i] - 128) / 128; sum += d * d; }
                    level(Math.sqrt(sum / buf.length) * 4);
                    m.raf = window.requestAnimationFrame(tick);
                })();
            }).catch(function () { /* no level: the CSS pulse stays */ });
        }
        function stopMeter() {
            var m = meter; meter = null; level(0);
            if (!m) return;
            if (m.raf) window.cancelAnimationFrame(m.raf);
            if (m.stream) m.stream.getTracks().forEach(function (t) { t.stop(); });
            if (m.ctx) m.ctx.close();
        }
        function note(text) { o.note.textContent = text || ''; o.note.hidden = !text; }
        function showToggle() {
            o.toggle.setAttribute('aria-pressed', readAloud ? 'true' : 'false');
            o.toggle.title = readAloud ? 'Reading replies aloud (click to turn off)' : 'Read replies aloud';
        }

        function stopSpeaking() {
            speaking++; // callbacks of the cancelled reply arrive later and must not touch the next one
            if (synth) synth.cancel();
            o.stop.hidden = true;
            if (o.drawer.getAttribute('data-sdv-voice') === 'speaking') state('idle');
        }

        function speak(text) {
            var parts = sentences(text);
            if (!synth || !parts.length) { state('idle'); return; }
            stopSpeaking();
            var turn = speaking, voice = pickVoice(lang, prefs.voice);
            o.queue = parts.map(function (part, i) { // kept on o: Chrome drops end events of utterances it garbage-collects
                var u = new window.SpeechSynthesisUtterance(part);
                u.lang = voice ? voice.lang : lang; if (voice) u.voice = voice;
                // Local voices report each word: the orb beats with them (online voices do not, so the CSS beat stays).
                u.onboundary = function () { if (turn === speaking) { level(0.9); setTimeout(function () { level(0.25); }, 140); } };
                u.onend = u.onerror = function () { if (turn === speaking && i === parts.length - 1) { o.stop.hidden = true; state('idle'); } };
                return u;
            });
            state('speaking'); o.stop.hidden = false;
            o.queue.forEach(function (u) { synth.speak(u); });
        }

        function setMic(on) {
            o.mic.setAttribute('aria-pressed', on ? 'true' : 'false');
            o.mic.setAttribute('aria-label', on ? 'Stop listening' : 'Speak to Copilot');
            o.mic.title = on ? 'Listening. Click to stop' : 'Speak to Copilot';
        }

        function listen() {
            stopSpeaking(); note('');
            try { recog = new Recognition(); } catch (e) { recog = null; note(ERRORS.network); return; }
            recog.lang = lang; recog.interimResults = true; recog.continuous = false; recog.maxAlternatives = 1;
            takenOver = false; failed = false; heard = '';
            base = o.input.value.trim() ? o.input.value.replace(/\s*$/, ' ') : '';
            recog.onresult = function (e) {
                var done = '', interim = '';
                for (var i = 0; i < e.results.length; i++) {
                    if (e.results[i].isFinal) done += e.results[i][0].transcript; else interim += e.results[i][0].transcript;
                }
                heard = done + interim;
                o.input.value = base + heard;
                o.input.dispatchEvent(new Event('input'));
            };
            recog.onerror = function (e) {
                if (e.error === 'aborted') return;
                failed = true;
                var msg = ERRORS[e.error] || 'Voice stopped. Press the mic to try again, or type instead.';
                if ((e.error === 'not-allowed' || e.error === 'service-not-allowed') && window.isSecureContext === false) msg += ' Voice also needs the admin area opened with https://.';
                note(msg);
            };
            recog.onend = function () {
                recog = null; setMic(false);
                if (o.drawer.getAttribute('data-sdv-voice') === 'listening') state('idle');
                if (failed || takenOver || !heard.trim()) { if (!failed && !takenOver && !base) note("I didn't hear anything. Press the mic and speak again."); return; }
                note('');
                voiceTurn = true;
                o.send();
                voiceTurn = false; // sending() already took it; a send that did not start must not make the next typed turn spoken
            };
            try { recog.start(); } catch (e) { recog = null; note('Voice could not start. Press the mic again.'); return; }
            setMic(true); state('listening'); startMeter();
            note('Listening… speak now. It sends when you pause. Click the mic again to stop.');
        }

        function stopListening(cancel) {
            if (!recog) return;
            if (cancel) { takenOver = true; recog.abort(); } else recog.stop();
        }

        if (!Recognition) {
            o.mic.hidden = true;
            o.input.title = 'Voice works in Chrome and Edge';
        } else {
            o.mic.addEventListener('click', function () { if (recog) stopListening(false); else listen(); });
            // Typing while the mic is on takes over: the words so far stay in the box to edit and send by hand.
            o.input.addEventListener('keydown', function (e) {
                if (recog && e.key !== 'Enter') { stopListening(true); note('Mic stopped. Edit the text and press Enter to send.'); }
            });
        }
        if (!synth) o.toggle.hidden = true;

        // Voice settings: language (for listening and speaking) and the voice, grouped Female / Male / Other.
        function option(parent, value, text) { var el = document.createElement('option'); el.value = value; el.textContent = text; parent.appendChild(el); return el; }
        function fillLangs() {
            var codes = {}; codes[lang] = 1;
            ((synth && synth.getVoices()) || []).forEach(function (v) { if (langOf(v)) codes[langOf(v)] = 1; });
            o.langSel.textContent = '';
            option(o.langSel, '', 'Browser language (' + (navigator.language || 'en-IN') + ')');
            Object.keys(codes).map(function (c) { return [langName(c), c]; }).sort().forEach(function (p) { option(o.langSel, p[1], p[0]); });
            o.langSel.value = prefs.lang || '';
        }
        function fillVoices() {
            var list = voicesFor(lang), groups = { female: 'Female voices', male: 'Male voices', '': 'Other voices' };
            o.voiceSel.textContent = '';
            option(o.voiceSel, '', list.length ? 'Automatic' : 'No voice for this language on this computer');
            Object.keys(groups).forEach(function (g) {
                var mine = list.filter(function (v) { return gender(v) === g; });
                if (!mine.length) return;
                var og = document.createElement('optgroup'); og.label = groups[g]; o.voiceSel.appendChild(og);
                mine.forEach(function (v) { option(og, v.voiceURI, v.name + (v.localService === false ? ' · online' : '')); });
            });
            o.voiceSel.value = list.some(function (v) { return v.voiceURI === prefs.voice; }) ? prefs.voice : '';
        }
        function savePrefs() { put(o.prefsKey, JSON.stringify(prefs)); }
        if (o.panel) {
            fillLangs(); fillVoices();
            if (synth && synth.addEventListener) synth.addEventListener('voiceschanged', function () { fillLangs(); fillVoices(); });
            o.settingsBtn.addEventListener('click', function () {
                var open = o.panel.hidden; o.panel.hidden = !open;
                o.settingsBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) { fillLangs(); fillVoices(); o.langSel.focus(); }
            });
            o.langSel.addEventListener('change', function () {
                prefs.lang = o.langSel.value; lang = prefs.lang || navigator.language || 'en-IN';
                if (!voicesFor(lang).some(function (v) { return v.voiceURI === prefs.voice; })) prefs.voice = '';
                savePrefs(); fillVoices();
            });
            o.voiceSel.addEventListener('change', function () { prefs.voice = o.voiceSel.value; savePrefs(); });
            o.testBtn.addEventListener('click', function () { speak("Hello. This is how I'll read Copilot's replies."); });
            if (!synth) { o.voiceSel.disabled = true; o.testBtn.hidden = true; }
        }
        showToggle();
        o.toggle.addEventListener('click', function () {
            readAloud = !readAloud; put(o.storageKey, readAloud ? '1' : '0'); showToggle();
            if (!readAloud) stopSpeaking();
        });
        o.stop.addEventListener('click', function () { stopSpeaking(); o.input.focus(); });
        state('idle');

        return {
            // Called when a message is sent: answers whether its reply is read aloud.
            sending: function () { var read = voiceTurn || readAloud; voiceTurn = false; stopSpeaking(); state('thinking'); return read; },
            replied: function (payload, read) { if (read) speak(speechText(payload)); else state('idle'); },
            stop: function () { stopListening(true); stopSpeaking(); note(''); state('idle'); }
        };
    }

    window.SahdevCloudCopilotVoice = { attach: attach, speechText: speechText, sentences: sentences };
})();
