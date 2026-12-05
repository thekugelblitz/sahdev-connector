// Synthesises the app's own notification sounds (no samples, no third-party audio) as 16-bit mono
// WAV at 32 kHz, into assets/sounds/ (played in the app) and android/app/src/main/res/raw/ (the
// notification channels' sounds). Run from mobile/:  node tool/synth_sounds.js
const fs = require('fs');
const path = require('path');

const RATE = 32000;
const note = (n) => 440 * Math.pow(2, (n - 69) / 12); // MIDI note number to Hz

/** One struck tone: partials [ratio, amplitude, decay seconds], a short attack, an exponential tail. */
function strike(buf, at, freq, partials, { gain = 1, attack = 0.004, detune = 0 } = {}) {
  const start = Math.round(at * RATE);
  const longest = Math.max(...partials.map((p) => p[2]));
  const len = Math.min(buf.length - start, Math.round(longest * 6 * RATE));
  for (let i = 0; i < len; i++) {
    const t = i / RATE;
    const env = Math.min(1, t / attack);
    let s = 0;
    for (const [ratio, amp, tau] of partials) {
      const f = freq * ratio * (1 + detune);
      s += amp * Math.exp(-t / tau) * Math.sin(2 * Math.PI * f * t);
    }
    buf[start + i] += gain * env * s;
  }
}

/** FM tone: a glass or metal tap whose brightness fades faster than its body. */
function fm(buf, at, freq, { ratio = 3.5, index = 2.2, tau = 0.5, indexTau = 0.12, gain = 1 } = {}) {
  const start = Math.round(at * RATE);
  const len = Math.min(buf.length - start, Math.round(tau * 6 * RATE));
  for (let i = 0; i < len; i++) {
    const t = i / RATE;
    const env = Math.min(1, t / 0.003) * Math.exp(-t / tau);
    const idx = index * Math.exp(-t / indexTau);
    buf[start + i] += gain * env * Math.sin(2 * Math.PI * freq * t + idx * Math.sin(2 * Math.PI * freq * ratio * t));
  }
}

/** A soft swelling chord with slow chorus, for the gentlest sound. */
function swell(buf, at, freqs, dur, gain = 1) {
  const start = Math.round(at * RATE);
  const len = Math.min(buf.length - start, Math.round(dur * RATE));
  for (let i = 0; i < len; i++) {
    const t = i / RATE;
    const env = Math.sin(Math.PI * Math.min(1, t / dur)) ** 1.6;
    let s = 0;
    for (const f of freqs) {
      s += Math.sin(2 * Math.PI * f * t) + 0.5 * Math.sin(2 * Math.PI * f * 1.003 * t + 1.1) + 0.12 * Math.sin(2 * Math.PI * f * 2 * t);
    }
    buf[start + i] += (gain * env * s) / freqs.length;
  }
}

/** A light room: a few damped echoes, so tones feel placed rather than dry. */
function room(buf, wet = 0.22) {
  const out = Float64Array.from(buf);
  const taps = [[0.029, 0.5], [0.041, 0.38], [0.067, 0.27], [0.089, 0.18], [0.131, 0.1]];
  for (const [delay, g] of taps) {
    const d = Math.round(delay * RATE);
    let lp = 0;
    for (let i = d; i < buf.length; i++) {
      lp += 0.35 * (buf[i - d] - lp); // a one-pole low-pass darkens each echo
      out[i] += wet * g * lp;
    }
  }
  return out;
}

function finish(buf, peak = 0.7) {
  let max = 0;
  for (const s of buf) max = Math.max(max, Math.abs(s));
  const fadeIn = Math.round(0.002 * RATE);
  const fadeOut = Math.round(0.06 * RATE);
  const out = new Int16Array(buf.length);
  for (let i = 0; i < buf.length; i++) {
    let s = (buf[i] / (max || 1)) * peak;
    if (i < fadeIn) s *= i / fadeIn;
    if (i > buf.length - fadeOut) s *= (buf.length - i) / fadeOut;
    out[i] = Math.round(Math.max(-1, Math.min(1, s)) * 32767);
  }
  return out;
}

function wav(samples) {
  const data = Buffer.from(samples.buffer);
  const h = Buffer.alloc(44);
  h.write('RIFF', 0); h.writeUInt32LE(36 + data.length, 4); h.write('WAVE', 8);
  h.write('fmt ', 12); h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(RATE, 24); h.writeUInt32LE(RATE * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34);
  h.write('data', 36); h.writeUInt32LE(data.length, 40);
  return Buffer.concat([h, data]);
}

const BELL = [[1, 1, 0.9], [2.0, 0.45, 0.6], [2.76, 0.3, 0.42], [5.4, 0.14, 0.2], [8.93, 0.06, 0.12]];
const MARIMBA = [[1, 1, 0.32], [3.93, 0.28, 0.09], [9.2, 0.06, 0.035]];
const TINE = [[1, 1, 0.55], [2.01, 0.12, 0.25], [5.87, 0.22, 0.06]];

const sounds = {
  // Three soft bells rising (E5, G#5, B5): the everyday chats-and-tickets sound.
  aurora: () => {
    const b = new Float64Array(Math.round(1.5 * RATE));
    [76, 80, 83].forEach((n, i) => strike(b, i * 0.085, note(n), BELL, { gain: 0.9 - i * 0.12 }));
    return room(b, 0.25);
  },
  // Two clear glass taps, the second a fifth up.
  glass: () => {
    const b = new Float64Array(Math.round(1.1 * RATE));
    fm(b, 0, note(84), { tau: 0.35, gain: 0.9 });
    fm(b, 0.12, note(91), { tau: 0.42, gain: 0.75 });
    return room(b, 0.2);
  },
  // Warm plucked tines (C6, G5, E6).
  kalimba: () => {
    const b = new Float64Array(Math.round(1.3 * RATE));
    strike(b, 0, note(84), TINE, { gain: 0.9 });
    strike(b, 0.11, note(79), TINE, { gain: 0.7 });
    strike(b, 0.22, note(88), TINE, { gain: 0.8 });
    return room(b, 0.22);
  },
  // A soft swell (A4, E5, A5): for quiet rooms.
  halo: () => {
    const b = new Float64Array(Math.round(1.2 * RATE));
    swell(b, 0, [note(69), note(76), note(81)], 1.15, 0.9);
    strike(b, 0.05, note(93), BELL, { gain: 0.12 });
    return room(b, 0.3);
  },
  // Two quiet wooden taps: present but never loud.
  tap: () => {
    const b = new Float64Array(Math.round(0.6 * RATE));
    strike(b, 0, note(79), MARIMBA, { gain: 0.8 });
    strike(b, 0.13, note(84), MARIMBA, { gain: 0.65 });
    return room(b, 0.18);
  },
  // A bright marimba run (C5 E5 G5 C6), twice: the ring for someone asking for a person. Loops cleanly.
  summit: () => {
    const b = new Float64Array(Math.round(1.6 * RATE));
    for (const base of [0, 0.62]) {
      [72, 76, 79, 84].forEach((n, i) => strike(b, base + i * 0.09, note(n), MARIMBA, { gain: 0.85 }));
    }
    return room(b, 0.2);
  },
  // Two bell tones like a modern call (A5 / C#6), three times: the more insistent ring.
  beacon: () => {
    const b = new Float64Array(Math.round(2.0 * RATE));
    for (let k = 0; k < 3; k++) {
      strike(b, k * 0.6, note(81), BELL, { gain: 0.85 });
      strike(b, k * 0.6 + 0.16, note(85), BELL, { gain: 0.75 });
    }
    return room(b, 0.2);
  },
};

const root = path.join(__dirname, '..');
const assets = path.join(root, 'assets', 'sounds');
const raw = path.join(root, 'android', 'app', 'src', 'main', 'res', 'raw');
fs.mkdirSync(raw, { recursive: true });
for (const [key, make] of Object.entries(sounds)) {
  const file = wav(finish(make()));
  fs.writeFileSync(path.join(assets, `${key}.wav`), file);
  console.log(`${key}.wav ${file.length} bytes`);
}
// Every sound the app offers is also a channel sound: copy the older ones into res/raw too.
for (const f of fs.readdirSync(assets).filter((f) => f.endsWith('.wav'))) {
  fs.copyFileSync(path.join(assets, f), path.join(raw, `sdv_${f.replace(/[^a-z0-9_.]/g, '_')}`));
}
