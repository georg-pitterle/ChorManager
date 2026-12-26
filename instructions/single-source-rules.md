# Eine Regel, eine Stelle

Gilt für jede Fachregel: Rechte, Sichtbarkeit, Zustände, Sperren, Fristen, Zielgruppen,
Sortierung, "wird X noch verwendet".

## Vor dem Schreiben

1. **Die Frage in einem Satz formulieren** ("Gehört diese Buchung zu einem Storno-Paar?")
   und im Bestand suchen, wer sie schon beantwortet: `src/Policies`, `src/Queries`,
   Methoden und Scopes der Modelle, `src/Services`, `src/Util`, `templates/`. Gesucht wird
   nach den beteiligten Spalten und Konstanten, nicht nur nach dem erwarteten Methodennamen.
2. **Gibt es eine Antwort, wird sie aufgerufen.** Passt sie nicht ganz, wird sie erweitert
   oder die Abweichung im Kommentar begründet. Keine zweite Abschrift.
3. **Gibt es keine, bekommt die Regel genau eine benannte Stelle**, sobald sie an mehr als
   einem Ort gebraucht wird.

## Paare, die dieselbe Quelle brauchen

- **Angebot und Gegenprobe:** Was ein Knopf, eine Auswahl oder ein Menüpunkt anbietet, prüft
  der Server beim Absenden mit derselben Regel.
- **Einzelfall und Menge:** die Frage an einer geladenen Zeile und dieselbe als Bedingung
  einer Abfrage. Lässt sich beides nicht zusammenlegen, stehen sie nebeneinander, verweisen
  aufeinander, und ein Test vergleicht ihre Antworten.
- **Seite und `fetch`:** beide Antwortwege weisen gleich ab und protokollieren gleich.
- **Rechte der angemeldeten Person:** Recht, Hierarchie-Stufe und Stimmgruppen liest nur
  `App\Util\SessionRights` (`SessionRights::current()->has('can_manage_events')`), nie
  `$_SESSION['can_…']`. Wer einen bestimmten Datensatz sehen oder ändern darf, beantwortet
  eine Policy. Wächter: `tests/Unit/TestSuite/RightsAreReadThroughSessionRightsTest`.
- **Vorlage und PHP:** Eine Vorlage liest die Antwort der Policy, sie baut sie nicht aus
  Sitzungsschlüsseln nach.

Gleicher Code allein ist keine doppelte Regel. Zwei Stellen, die nur zufällig gleich
aussehen und sich unabhängig ändern dürfen, bleiben getrennt.

## Warum

Doppelt formulierte Regeln sind eine der häufigsten Fundarten des rotierenden Reviews: Das
Storno-Paar stand fünfmal da (Lauf 114), "Posten in Verwendung" zweimal (Lauf 116). Solange
die Abschriften übereinstimmen, bleibt jeder Test grün. Der Fehler entsteht erst bei der
nächsten Änderung, die eine davon vergisst.
