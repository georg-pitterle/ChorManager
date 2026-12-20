// MIDI-Dateien im Probenmaterial abspielen, ohne html-midi-player.
//
// html-midi-player hing an @magenta/music, das seit 2022 keine Version mehr
// bekommt und 144 der 185 npm-Pakete nachzog (TensorFlow, Notensatz, alte
// protobufjs-Stände). Zum Abspielen nutzte Magenta davon nur zwei Dinge: das
// Zerlegen der Datei mit @tonejs/midi und den Klang aus Tone. Genau die zwei
// stehen jetzt direkt hier - mit Magentas einfachem Synthesizer nachgebaut,
// damit die Dateien so klingen wie zuvor: ein mehrstimmiger Synthesizer für
// die Stimmen, ein Dreieck-Synthesizer (+5 dB) für Bass-Programme 32-39 und
// dasselbe Schlagzeug-Set für Kanal 10.
//
// Braucht window.Tone (vendor/tone/Tone.js), window.Midi
// (vendor/tonejs-midi/Midi.js) und media-player.js davor.
(function (root) {
    // Magentas DEFAULT_DRUM_PITCH_CLASSES: je Zeile die Tonhöhen eines
    // Instruments - Bassdrum, Snare, Hi-Hat zu, Hi-Hat offen, Toms tief,
    // mittel, hoch, Crash, Ride.
    const DRUM_PITCH_CLASSES = [
        [36, 35],
        [38, 27, 28, 31, 32, 33, 34, 37, 39, 40, 56, 65, 66, 75, 85],
        [42, 44, 54, 68, 69, 70, 71, 73, 78, 80],
        [46, 67, 72, 74, 79, 81],
        [45, 29, 41, 61, 64, 84],
        [48, 47, 60, 63, 77, 86, 87],
        [50, 30, 43, 62, 76, 83],
        [49, 55, 57, 58],
        [51, 52, 53, 59, 82],
    ];

    const DRUM_CLASS_BY_PITCH = new Map();
    DRUM_PITCH_CLASSES.forEach((pitches, index) => {
        pitches.forEach((pitch) => DRUM_CLASS_BY_PITCH.set(pitch, index));
    });

    function notesFromMidi(midi) {
        const notes = [];
        let duration = 0;

        midi.tracks.forEach((track) => {
            track.notes.forEach((note) => {
                // Magenta: Anschlag auf 0..127 (floor(v * 128)), beim Spielen / 127.
                const velocity = Math.min(1, Math.floor(note.velocity * 128) / 127);
                notes.push({
                    time: note.time,
                    duration: note.duration,
                    pitch: note.midi,
                    velocity,
                    program: track.instrument.number,
                    isDrum: track.instrument.percussion,
                });
                duration = Math.max(duration, note.time + note.duration);
            });
        });

        notes.sort((a, b) => a.time - b.time);

        return { notes, duration };
    }

    function synthKindFor(note) {
        if (note.isDrum) {
            return 'drum';
        }

        return note.program >= 32 && note.program <= 39 ? 'bass' : 'poly';
    }

    function drumClassFor(pitch) {
        return DRUM_CLASS_BY_PITCH.has(pitch) ? DRUM_CLASS_BY_PITCH.get(pitch) : null;
    }

    // Wie html-midi-player: Steht die Position hinter der letzten Note, gibt
    // es nichts mehr zu hören - dann beginnt es von vorn.
    function startOffsetFor(notes, position) {
        return notes.some((note) => note.time > position) ? position : 0;
    }

    function scheduleFrom(notes, offset, rate) {
        return notes
            .filter((note) => note.time >= offset)
            .map((note) => ({
                at: (note.time - offset) / rate,
                duration: note.duration / rate,
                note,
            }));
    }

    function songPosition(offset, elapsed, rate, duration) {
        return Math.min(duration, offset + elapsed * rate);
    }

    const api = { notesFromMidi, synthKindFor, drumClassFor, startOffsetFor, scheduleFrom, songPosition };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }

    if (!root.customElements || !root.ChorMediaPlayer || !root.Tone || !root.Midi) {
        return;
    }

    const Tone = root.Tone;

    // Ein Satz Klangerzeuger für die ganze Seite, wie Magentas DrumKit-Singleton.
    // Es spielt ohnehin immer nur ein Abspieler.
    let instruments = null;

    function createInstruments() {
        const tom = { pitchDecay: 0.008, envelope: { attack: 0.01, decay: 0.5, sustain: 0 } };
        const hihat = { harmonicity: 5.1, modulationIndex: 32, resonance: 4000, octaves: 1 };

        const drums = {
            kick: new Tone.MembraneSynth().toDestination(),
            snare: new Tone.NoiseSynth({
                noise: { type: 'white' },
                envelope: { attack: 0.005, decay: 0.05, sustain: 0.1, release: 0.4 },
            }).toDestination(),
            closedHihat: new Tone.MetalSynth(Object.assign({
                envelope: { attack: 0.001, decay: 0.1, release: 0.8 },
            }, hihat)).toDestination(),
            openHihat: new Tone.MetalSynth(Object.assign({
                envelope: { attack: 0.001, decay: 0.5, release: 0.8, sustain: 1 },
            }, hihat)).toDestination(),
            tomLow: new Tone.MembraneSynth(tom).toDestination(),
            tomMid: new Tone.MembraneSynth(tom).toDestination(),
            tomHigh: new Tone.MembraneSynth(tom).toDestination(),
            crash: new Tone.MetalSynth({
                envelope: { attack: 0.001, decay: 1, release: 3 },
                harmonicity: 5.1,
                modulationIndex: 64,
                resonance: 4000,
                octaves: 1.5,
            }).toDestination(),
            ride: new Tone.MetalSynth().toDestination(),
        };

        // Magentas Aufrufe stammen aus der Tone-13-API; hier dieselben Klänge in
        // der heutigen: Frequenz der Becken als Note, feste Anschläge wie dort.
        const drumPlayers = [
            (time, velocity) => drums.kick.triggerAttackRelease('C2', '8n', time, velocity),
            (time, velocity) => drums.snare.triggerAttackRelease('16n', time, velocity),
            (time) => drums.closedHihat.triggerAttackRelease(400, 0.1, time, 0.3),
            (time) => drums.openHihat.triggerAttackRelease(400, 0.5, time, 0.3),
            (time, velocity) => drums.tomLow.triggerAttack('G3', time, velocity * 0.5),
            (time, velocity) => drums.tomMid.triggerAttack('C4', time, velocity * 0.5),
            (time, velocity) => drums.tomHigh.triggerAttack('F4', time, velocity * 0.5),
            (time) => drums.crash.triggerAttackRelease(300, 1, time, 1),
            (time) => drums.ride.triggerAttackRelease(200, 0.5, time, 0.5),
        ];

        return {
            poly: new Tone.PolySynth().toDestination(),
            bass: new Tone.Synth({ volume: 5, oscillator: { type: 'triangle' } }).toDestination(),
            drumPlayers,
        };
    }

    function playNote(time, event) {
        const note = event.note;
        const kind = synthKindFor(note);

        if (kind === 'drum') {
            const drumClass = drumClassFor(note.pitch);
            if (drumClass !== null) {
                instruments.drumPlayers[drumClass](time, note.velocity);
            }
            return;
        }

        const frequency = Tone.Frequency(note.pitch, 'midi').toFrequency();
        instruments[kind].triggerAttackRelease(frequency, event.duration, time, note.velocity);
    }

    class MidiPlayer extends root.ChorMediaPlayer.BasePlayer {
        constructor() {
            super();
            this._generation = 0;
            this._part = null;
        }

        _unlock() {
            const started = Tone.start();
            if (started && typeof started.catch === 'function') {
                started.catch(() => {});
            }
        }

        _load() {
            return root.fetch(this.src, { credentials: 'same-origin' })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error('Die Datei ließ sich nicht laden (' + response.status + ').');
                    }

                    return response.arrayBuffer();
                })
                .then((buffer) => {
                    const parsed = notesFromMidi(new root.Midi(buffer));
                    this._notes = parsed.notes;
                    this._length = parsed.duration;
                    if (!instruments) {
                        instruments = createInstruments();
                    }
                });
        }

        _duration() {
            return this._length || 0;
        }

        _startOffset(position) {
            return startOffsetFor(this._notes, position);
        }

        _play(offset, rate) {
            const transport = Tone.getTransport();
            transport.stop();
            transport.cancel(0);

            const events = scheduleFrom(this._notes, offset, rate);
            this._part = new Tone.Part(playNote, events.map((event) => [event.at, event]));
            this._part.start(0);

            // Das Ende über einen Timer statt Tone.Draw: Draw hängt an
            // requestAnimationFrame und verwirft Verspätetes - im Hintergrund-Tab
            // oder bei gesperrtem Handy ging das Ende sonst verloren. Die
            // Planungsnummer lässt ein Ende aus einer früheren Planung (vor
            // Springen oder Tempowechsel) ins Leere laufen.
            const generation = ++this._generation;
            const endAt = Math.max(0, (this._length - offset) / rate);
            transport.scheduleOnce((time) => {
                const delay = Math.max(0, (time - Tone.now()) * 1000);
                root.setTimeout(() => {
                    if (generation === this._generation) {
                        this._finished();
                    }
                }, delay);
            }, endAt);

            this._offset = offset;
            this._playRate = rate;
            transport.start();
        }

        _halt() {
            this._generation++;
            // Der Transport ist global. Nur wer ihn gerade nutzt, räumt ihn auf -
            // sonst hielte ein längst gestoppter Abspieler den laufenden an.
            if (!this._part) {
                return;
            }
            const transport = Tone.getTransport();
            this._part.dispose();
            this._part = null;
            transport.stop();
            transport.cancel(0);
            if (instruments) {
                instruments.poly.releaseAll();
                instruments.bass.triggerRelease();
            }
        }

        _currentPosition() {
            return songPosition(this._offset, Tone.getTransport().seconds, this._playRate, this._length);
        }

        _seekTo(position) {
            this._halt();
            this._play(position, this._rate);
        }

        _applyRate(rate) {
            const position = this._currentPosition();
            this._halt();
            this._play(position, rate);
        }

        _applyVolume(volume, muted) {
            const destination = Tone.getDestination();
            const silent = muted || volume === 0;
            destination.mute = silent;
            if (!silent) {
                destination.volume.value = Tone.gainToDb(volume);
            }
        }
    }

    if (!root.customElements.get('midi-player')) {
        root.customElements.define('midi-player', MidiPlayer);
    }
})(typeof window !== 'undefined' ? window : globalThis);
