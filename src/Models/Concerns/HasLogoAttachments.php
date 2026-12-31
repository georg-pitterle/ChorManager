<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Attachment;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Logo-Dateien einer Entität, getrennt von ihren übrigen Anhängen.
 *
 * Voraussetzung sind HasEntityAttachments und eine Konstante
 * `LOGO_ENTITY_TYPE` auf dem Modell. Eine eigene Trait und keine Methode am
 * Sponsor: Beziehungen über entity_id stehen nur in den Concerns, darüber
 * wacht tests/Unit/Models/EntityRelationTraitsTest.
 */
trait HasLogoAttachments
{
    /**
     * Die Logo-Dateien, alphabetisch. Nur die Metadaten, wie bei
     * attachments(): den Inhalt holt, wer ihn ausliefert.
     *
     * Die Reihenfolge kommt aus `Attachment::scopeByFileName()` und steht in
     * `HasEntityAttachments::attachmentsOfType()`, also auch hier. Vorher stand an
     * dieser Stelle eine eigene Fassung ohne zweiten Sortierschlüssel, und zwei
     * gleich benannte Logo-Dateien standen zwischen zwei Aufrufen verschieden herum.
     *
     * @return HasMany<Attachment, $this>
     */
    public function logos(): HasMany
    {
        return $this->attachmentsOfType(static::LOGO_ENTITY_TYPE);
    }
}
