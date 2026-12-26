<?php

namespace App\Services\Forms;

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Forms\Formula\FormulaException;
use App\Models\Form;
use App\Models\FormVersion;
use App\Services\Export\PaperData;
use App\Services\ReportingRules;
use InvalidArgumentException;
use TypeError;

/**
 * The paper preview of a definition (B10, L151): the paper model (L109) filled with sample answers
 * and marked "Sample": no reference, no verify code, no QR code. The calculated fields are worked
 * out as a save would (the client is never trusted). Nothing is stored and nothing is audited. The
 * builder draws any definition it sends; the owner's review draws the version's own only.
 */
final class PaperPreview
{
    /** @return array<string, mixed> the paper model */
    public static function draw(Form $form, FormVersion $version, array $definition, array $answers, string $locale): array
    {
        $conferenceId = (int) $form->conference_id;
        $cycle = in_array($definition['cycle'] ?? null, ReportingRules::CYCLES, true) ? $definition['cycle'] : $form->cycle;

        return PaperData::fromDefinition($definition, self::sampleAnswers($definition, $answers), [
            'form_key' => $form->key,
            'conference_id' => $conferenceId,
            'version' => (int) $version->version,
            'locale' => $locale,
            // Label tokens ({m}, {y}, {qs} …) print the current period of the definition's cycle.
            'period' => FormImpact::currentPeriod($cycle, $conferenceId),
        ]);
    }

    /** Sample answers with the calculated fields worked out; answers the engine cannot read are drawn as typed. */
    private static function sampleAnswers(array $definition, array $answers): array
    {
        try {
            return Calculator::recalculate(new Definition($definition), $answers);
        } catch (InvalidArgumentException|FormulaException|TypeError) {
            return $answers;
        }
    }
}
