// Daten für das Szenario "Abspieler im Probenmaterial": ein Projekt, ein Lied mit
// Übe-Audio und MIDI-Begleitung.

export const PLAYER_PROJECT = {
    name: 'Abspieler-Probe Winterkonzert',
    description: 'Probenmaterial mit Übe-Audio und MIDI-Begleitung',
    startDate: '2026-11-01',
    endDate: '2027-02-28',
};

export const PLAYER_SONG = {
    title: 'Abendlied für Übende',
    composer: 'Josef Rheinberger',
    duration: '3:00',
};

// MIDI-Zahl variabler Länge (7 Bit je Byte).
function delta(ticks) {
    const bytes = [ticks & 0x7f];
    let rest = ticks >> 7;
    while (rest > 0) {
        bytes.unshift((rest & 0x7f) | 0x80);
        rest >>= 7;
    }
    return bytes;
}

function chunk(type, bytes) {
    const length = bytes.length;
    return [...Buffer.from(type, 'ascii'), (length >>> 24) & 0xff, (length >>> 16) & 0xff, (length >>> 8) & 0xff, length & 0xff, ...bytes];
}

/**
 * Vierstimmige MIDI-Datei, acht Takte zu 100 bpm (gut 19 Sekunden) - wie die
 * Seed-Datei aus DevSeedAttachmentFixtures::midi().
 */
export function midiFile() {
    const bar = 4 * 480;
    const voices = [
        [72, 72, 71, 72, 72, 74, 71, 72],
        [67, 69, 67, 67, 69, 69, 67, 67],
        [64, 65, 62, 64, 64, 65, 62, 64],
        [48, 53, 43, 48, 45, 50, 43, 48],
    ];
    const end = [0x00, 0xff, 0x2f, 0x00];
    const tracks = [chunk('MTrk', [0x00, 0xff, 0x51, 0x03, 0x09, 0x27, 0xc0, ...end])];
    voices.forEach((pitches, channel) => {
        const events = [0x00, 0xc0 | channel, 52];
        pitches.forEach((pitch) => {
            events.push(0x00, 0x90 | channel, pitch, 80, ...delta(bar), 0x80 | channel, pitch, 0x40);
        });
        tracks.push(chunk('MTrk', [...events, ...end]));
    });
    const header = chunk('MThd', [0x00, 0x01, 0x00, tracks.length, 0x01, 0xe0]);

    return Buffer.from([...header, ...tracks.flat()]);
}

/** Stille MP3 aus gleichen MPEG-1-Layer-III-Rahmen (128 kbit/s, 44,1 kHz), rund 10 Sekunden. */
export function mp3File() {
    const frame = Buffer.alloc(417);
    frame.set([0xff, 0xfb, 0x90, 0x64], 0);

    return Buffer.concat(Array.from({ length: 380 }, () => frame));
}
