# Förderungen

Für Förderanträge – etwa beim Chorverband oder bei der Gemeinde – müssen die Ausgaben nach den **Posten des Förderformulars** sortiert und mit Rechnungen belegt werden. Statt im Kassabuch zusammenzusuchen und Belege einzeln herunterzuladen, findest du hier alles an einem Ort:

- die **Ausgaben eines Zeitraums, summiert je Posten**, mit aufklappbaren Rechnungen und einem Anteil in Prozent je Posten
- **Förderprojekte** mit einem Kostenplan vorab und der Abrechnung (Plan gegen tatsächliche Kosten) danach
- alle **Rechnungen als ZIP** oder als **Paket fürs Förderportal**, das die Grenzen des Portals schon einhält
- Hinweise auf **Ausgaben ohne Posten**, die sich direkt von dort zuordnen lassen

Alle Zahlen kommen aus dem Kassabuch. Stornierte Buchungen und ihre Gegenbuchungen zählen nicht mit.

> **Berechtigung:** Den Menüpunkt **Förderungen** (im Bereich **Finanzen**, neben Kassa, Budget und Sponsoring) siehst du nur, wenn das Modul in deiner Installation aktiv ist **und** deine Rolle das Recht **"Förderungen verwalten"** hat. Ohne dieses Recht verweigert der Server die Seiten auch beim direkten Aufruf. Fehlt der Menüpunkt, frag den Administrator, ob das Modul aktiviert ist und das Recht bei deiner Rolle unter **Administration → Rollen & Rechte** eingeschaltet ist.

## 1. Zwei Arten von Förderungen

| Art | Wann | Wo |
| --- | --- | --- |
| **Laufende Kosten** | Förderung im Nachhinein: Ausgaben eines Zeitraums werden eingereicht, z. B. Jänner bis Juni. Der Zeitraum muss nicht dem Geschäftsjahr folgen. | Tab **Laufende Kosten** – siehe [Laufende Kosten und Posten](grants-running-costs) |
| **Förderprojekt** | Förderung im Vorhinein: erst ein Kostenplan je Posten, nach dem Projekt die Abrechnung mit den tatsächlichen Ausgaben. | Tab **Projekte** – siehe [Förderprojekte](grants-projects) |

## 2. Wie eine Ausgabe zu ihrem Posten kommt

Ein **Posten** ist eine Zeile des Förderformulars, z. B. "Raummiete Proben" oder "Fahrtkosten". Die Liste der Posten pflegst du selbst (siehe [Posten verwalten](grants-running-costs#3-posten-verwalten)).

Jede Ausgabe im Kassabuch bekommt ihren Posten auf einem von zwei Wegen:

1. **Über ihre Gruppe.** Du ordnest einer Gruppe des Kassabuchs einmal einen Posten zu (z. B. Gruppe "Raummiete" → Posten "Raummiete Proben"). Alle Ausgaben dieser Gruppe zählen dann zu diesem Posten – ohne dass beim Buchen etwas zusätzlich zu tun wäre.
2. **An der Buchung selbst.** Passt die Gruppe nicht oder liefern die Gruppen einer Buchung mehrere Posten, setzt du den Posten direkt an der Buchung. Er gilt dann **vor** dem der Gruppe. Das geht im Buchungsdialog oder für viele Buchungen auf einmal in der Stapelleiste des Kassabuchs – siehe [Posten an Buchungen setzen](grants-running-costs#4-posten-an-buchungen-setzen).

Gruppen, die zu einem Förderprojekt gehören, liefern **keinen** Posten. Die Buchungen einer Projektgruppe tragen ihren Posten selbst.

Eine Ausgabe, deren Posten sich nicht ergibt, verschwindet nicht still: Sie steht in einem gelben **Hinweis** oberhalb der Postenzeilen und lässt sich von dort zuordnen.

## Anleitungen

- [Laufende Kosten und Posten](grants-running-costs) – Förderübersicht für einen Zeitraum, Anteil je Posten, Posten verwalten und zuordnen, Rechnungen herunterladen und das Paket fürs Förderportal
- [Förderprojekte](grants-projects) – Kostenplan, Abrechnung gegen die tatsächlichen Ausgaben und Rechnungen eines Projekts

## Häufige Stolperfallen

- **Menüpunkt fehlt.** Das Modul ist nicht aktiv oder deiner Rolle fehlt das Recht **"Förderungen verwalten"**. Der Administrator kann beides klären.
- **Eine Ausgabe fehlt in den Postenzeilen.** Sie hat keinen eindeutigen Posten (die Gruppe hat keinen, oder die Gruppen der Buchung liefern mehrere verschiedene) und steht im gelben Hinweis. Weise ihr dort oder im Kassabuch einen Posten zu.
- **Einnahmen tauchen nicht auf.** Die Übersicht zeigt nur Ausgaben.
