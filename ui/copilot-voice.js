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

    function pickVoice(lang) {
        if (!synth) return null;
        var voices = synth.getVoices() || [], want = lang.toLowerCase().replace('_', '-'), base = want.split('-')[0];
        var exact = voices.filter(function (v) { return String(v.lang).toLowerCase().replace('_', '-') === want; });
        var near = voices.filter(function (v) { return String(v.lang).toLowerCase().split(/[-_]/)[0] === base; });
        return exact[0] || near[0] || null;
    }

    var ERRORS = {
        'not-allowed': 'The microphone is blocked for this site. Click the lock or mic icon in the address bar, set Microphone to Allow, then press the mic again.',
        'service-not-allowed': 'The microphone is blocked for this site. Click the lock or mic icon in the address bar, set Microphone to Allow, then press the mic again.',
        'no-speech': "I didn't hear anything. Press the mic and speak again.",
        'audio-capture': 'No microphone was found. Plug one in or check your computer\'s sound settings, then press the mic again.',
        'network': 'Voice needs the internet to turn speech into text and could not reach it. Check the connection and try again, or type instead.',
        'language-not-supported': 'Your browser cannot listen in this language. Type instead, or change the browser language to English.'
    };

    function attach(o) {
        var lang = navigator.language || 'en-IN';
        var get = function () { try { return localStorage.getItem(o.storageKey); } catch (e) { return null; } };
        var put = function (v) { try { localStorage.setItem(o.storageKey, v); } catch (e) { /* private mode */ } };
        var readAloud = get() === '1';
        var recog = null, takenOver = false, failed = false, heard = '', base = '', voiceTurn = false, speaking = 0;
        if (synth) synth.getVoices(); // Chrome loads its voice list on first ask

        function state(s) { o.drawer.setAttribute('data-sdv-voice', s); }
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
            var turn = speaking, voice = pickVoice(lang);
            o.queue = parts.map(function (part, i) { // kept on o: Chrome drops end events of utterances it garbage-collects
                var u = new window.SpeechSynthesisUtterance(part);
                u.lang = voice ? voice.lang : lang; if (voice) u.voice = voice;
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
            setMic(true); state('listening');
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
        showToggle();
        o.toggle.addEventListener('click', function () {
            readAloud = !readAloud; put(readAloud ? '1' : '0'); showToggle();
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
