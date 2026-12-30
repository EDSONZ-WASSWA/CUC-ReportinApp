<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One giver on a church's list (L303.1, D32, D93): name and gender only, with the notice version the
 * giver was told and when they agreed (D47). Personal data under D2: read only through GivingAccess.
 * Never shared between churches; a merged giver points to the one kept.
 */
class Giver extends Model
{
    use BelongsToConference, SoftDeletes;

    public const GENDERS = ['M', 'F'];

    protected $table = 'givers';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return ['informed_at' => 'datetime', 'merged_at' => 'datetime', 'anonymised_at' => 'datetime', 'notice_version' => 'integer'];
    }

    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function adder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /**
     * The name for search (L303.2): lower case, accents removed, every run of other characters one
     * space, trimmed.
     */
    public static function normalise(string $name): string
    {
        $text = mb_strtolower(trim($name));
        $ascii = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($text, \Normalizer::FORM_D) : $text;
        $ascii = (string) preg_replace('/\p{Mn}+/u', '', $ascii);
        $ascii = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $ascii);

        return mb_substr(trim($ascii), 0, 120);
    }

    /** The giver whose history this one's rows count under: itself, or the end of its merge chain. */
    public function keptId(): int
    {
        $giver = $this;
        $seen = [];
        while ($giver->merged_into_id !== null && ! isset($seen[$giver->id])) {
            $seen[$giver->id] = true;
            $next = self::query()->find($giver->merged_into_id);
            if ($next === null) {
                break;
            }
            $giver = $next;
        }

        return (int) $giver->id;
    }
}
