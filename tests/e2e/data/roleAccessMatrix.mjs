// Repräsentative, IMMER registrierte (nicht modul-gegatete) geschützte GET-Routen und das je
// Route von RoleMiddleware geforderte Recht (ODER-Semantik über die aufgeführten Spalten).
// Verifiziert gegen src/Routes.php + src/Middleware/RoleMiddleware.php. Modul-gegatete Bereiche
// stehen getrennt darunter in MODULE_ROUTES, weil sie je nach FEATURE_*-Env 404 liefern.
export const PROTECTED_ROUTES = [
    { path: '/users', requires: ['can_manage_users', 'can_manage_own_voice_group'] },
    { path: '/attendance', requires: ['can_manage_own_voice_group', 'can_manage_attendance_all'] },
    { path: '/event-types', requires: ['can_manage_events'] },
    { path: '/roles', requires: ['can_manage_roles'] },
    { path: '/settings', requires: ['can_manage_master_data'] },
    { path: '/projects/members', requires: ['can_manage_project_members', 'can_assign_own_voice_group_to_project'] },
    { path: '/song-library', requires: ['can_manage_song_library'] },
    { path: '/admin/mail-queue', requires: ['can_manage_mail_queue'] },
    { path: '/backups', requires: ['can_manage_backups'] },
    { path: '/storage', requires: ['can_manage_storage'] },
    { path: '/voice-group-lists', requires: ['can_keep_voice_group_lists'] },
];

// Projekt für die Aufgabenroute: Sie hängt an einem bestimmten Projekt, und mit einer erfundenen
// Kennung wäre "Projekt fehlt" (404) nicht von "Modul aus" (404) zu unterscheiden.
export const MATRIX_PROJECT = {
    name: 'Rechte-Matrix Frühjahr',
    description: 'Projekt für die Rechteprüfung der Aufgaben',
    startDate: '2027-01-10',
    endDate: '2027-05-30',
};

// Dieselbe Matrix für die abschaltbaren Module. Ob ein Modul läuft, fragt das Szenario zur
// Laufzeit ab; ausgeschaltete stehen als Anmerkung "Modul aus" im Testbericht.
//
// navExact: Der Pfad ist Anfang einer Unterseite mit weiterem Kreis - das Newsletter-Archiv
// sieht jedes Mitglied, die Sponsoring-Zahlungen auch, wer die Finanzen führt. Geprüft wird
// dort nur der Link auf genau diese Seite.
//
// Nicht enthalten: /files (kein Rollenrecht, es entscheiden die Freigaben des Ordners) und das
// Notenarchiv (verlangt zwei Rechte zugleich, "requires" kennt nur ODER).
export const MODULE_ROUTES = [
    { module: 'Umfragen', path: '/polls/create', requires: ['can_manage_polls'] },
    { module: 'Programme', path: '/programs', requires: ['can_manage_programs'] },
    { module: 'Förderungen', path: '/grants', requires: ['can_manage_grants'] },
    { module: 'Finanzen', path: '/finances', requires: ['can_read_finances', 'can_manage_finances'] },
    { module: 'Budget', path: '/budget', requires: ['can_read_finances', 'can_manage_finances', 'can_manage_budget'] },
    {
        module: 'Sponsoring',
        path: '/sponsoring',
        requires: ['can_manage_sponsoring', 'can_create_own_sponsorships'],
        navExact: true,
    },
    {
        module: 'Sponsoring',
        path: '/sponsoring/payments',
        requires: ['can_manage_sponsoring', 'can_manage_finances', 'can_create_own_sponsorships'],
    },
    { module: 'Newsletter', path: '/newsletters', requires: ['can_manage_newsletters'], navExact: true },
    { module: 'Aufgaben', path: '/projects/{projectId}/tasks', requires: ['can_manage_tasks'] },
];

// Ein Passwort für alle Test-Mitglieder (wird nach dem Anlegen direkt in der DB gesetzt, siehe
// steps/authz.mjs - das UI-Formular vergibt kein Passwort).
export const MEMBER_PASSWORD = 'AuthzPass1234!';

// Je geseedeter Rolle genau ein Mitglied mit GENAU dieser einen Rolle. Stimmgruppe/Untergruppe
// sind für den Autorisierungstest irrelevant, werden aber vom createMember-Baustein verlangt -
// deshalb einheitlich Sopran 1. Namen deutsch mit echten Umlauten.
export const ROLE_MEMBERS = [
    { firstName: 'Rolle', lastName: 'Admin', email: 'role.admin@chor.local', role: 'Admin', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Rolle', lastName: 'Vorstand', email: 'role.vorstand@chor.local', role: 'Vorstand', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Rolle', lastName: 'Chorleitung', email: 'role.chorleitung@chor.local', role: 'Chorleitung', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Rolle', lastName: 'Stimmvertretung', email: 'role.stimmvertretung@chor.local', role: 'Stimmvertretung', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Rolle', lastName: 'Ersatzvertretung', email: 'role.ersatzvertretung@chor.local', role: 'Ersatzvertretung', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Rolle', lastName: 'Mitglied', email: 'role.mitglied@chor.local', role: 'Mitglied', group: 'Sopran', sub: 'Sopran 1' },
];
