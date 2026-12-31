<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Attachment;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Die Anhänge einer Entität, angebunden über `entity_type`/`entity_id`.
 *
 * Projekt, Aufgabe, Lied, Sponsor, Vereinbarung und Buchung hatten dieselben
 * zwei Zeilen sechsmal im Baum stehen - unterschiedlich war allein der
 * `entity_type`. Gleiche Begründung wie bei HasEntityComments: Eine Regel, die
 * sechsmal dasteht, wird irgendwann an fünf Stellen gepflegt.
 *
 * Voraussetzung ist eine Konstante `ENTITY_TYPE` auf dem Modell; darüber wacht
 * tests/Unit/Models/EntityRelationTraitsTest.
 *
 * Die Beziehung lädt nur die Metadaten, nie `file_content`. Jede Übersicht
 * erreicht die Anhänge über diese Beziehung, und ein `select *` zog dort jeden
 * BLOB durch den Speicher - im Repertoire mit rund 100 MB Liedanhängen bis zum
 * Speicherlimit und einer leeren 500-Seite. Den Inhalt holen die Stellen, die
 * ihn ausliefern, mit einer eigenen Abfrage
 * (tests/Feature/AttachmentRelationBlobLoadFeatureTest).
 *
 * Sie liefert außerdem eine zugesicherte Reihenfolge: nach Dateiname, die Kennung
 * bricht den Gleichstand (`Attachment::scopeByFileName()`). Bis zur Antwort auf
 * Review-Lauf 121 trug die nur die Liedbibliothek, und zwar an vier Aufrufstellen
 * selbst aufgeschrieben; Aufgabe, Buchung, Sponsor und Förderprojekt bekamen ihre
 * Anhänge in der Reihenfolge der Datenbank, und die ist ohne `ORDER BY` nicht
 * zugesichert - dieselbe Liste konnte zwischen zwei Aufrufen anders herum stehen.
 *
 * Wer eine andere Reihenfolge braucht, setzt sie am Aufruf: Die Belege eines
 * Förderprojekts stehen in Hochlade-Reihenfolge, weil ihre Nummerierung im Paket
 * zur Aufstellung passen muss (`GrantAttachmentFiles::ofFinance()`).
 */
trait HasEntityAttachments
{
    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->attachmentsOfType(static::ENTITY_TYPE);
    }

    /**
     * Die Anhänge unter einem bestimmten entity_type. Der Sponsor führt seine
     * Logo-Dateien unter einem eigenen Typ (HasLogoAttachments) und braucht
     * dieselbe Beziehung ein zweites Mal - ohne sie abzuschreiben.
     *
     * @return HasMany<Attachment, $this>
     */
    protected function attachmentsOfType(string $entityType): HasMany
    {
        return $this->hasMany(Attachment::class, 'entity_id', 'id')
            ->select(array_map(
                static fn (string $column): string => 'attachments.' . $column,
                Attachment::METADATA_COLUMNS
            ))
            ->where('entity_type', $entityType)
            ->byFileName();
    }
}
