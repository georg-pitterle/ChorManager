// Daten für das Szenario "Offline üben": ein Mitglied, das sich abmelden darf, ohne die
// geteilte Admin-Sitzung der anderen Szenarien zu beenden, und ein Projekt mit Dateien.

export const OFFLINE_MEMBER = {
    firstName: 'Frieda',
    lastName: 'Zugfährerin',
    email: 'frieda.offline@chor.local',
    group: 'Alt',
    sub: 'Alt 1',
};

export const OFFLINE_MEMBER_PASSWORD = 'OfflineUeben1!';

export const OFFLINE_PROJECT = {
    name: 'Offline-Probe Frühlingskonzert',
    description: 'Probenmaterial zum Üben ohne Netz',
    startDate: '2026-11-01',
    endDate: '2027-06-30',
};

export const OFFLINE_SONG = {
    title: 'Frühlingsgruß im Tunnel',
    composer: 'Robert Schumann',
    duration: '2:30',
};

/** Einseitige PDF mit gültiger Querverweistabelle. */
export function pdfFile() {
    const objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] >>',
    ];
    let body = '%PDF-1.4\n';
    const offsets = objects.map((object, index) => {
        const offset = body.length;
        body += `${index + 1} 0 obj\n${object}\nendobj\n`;
        return offset;
    });
    const start = body.length;
    body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
    body += offsets.map((offset) => `${String(offset).padStart(10, '0')} 00000 n \n`).join('');
    body += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${start}\n%%EOF\n`;

    return Buffer.from(body, 'latin1');
}
