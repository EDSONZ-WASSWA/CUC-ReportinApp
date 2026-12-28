<?php

namespace App\Models;

use App\Models\Concerns\BelongsToConference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use BelongsToConference, SoftDeletes;

    protected $table = 'announcements';

    /** Generated and system columns are never mass-assigned. */
    protected $guarded = ['id', 'alive_key', 'conference_key', 'subject_key', 'active_pastor_district', 'created_at', 'updated_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'published_at' => 'datetime',
            'edited_at' => 'datetime',
            'hidden_at' => 'datetime',
            'attachment_size' => 'integer',
        ];
    }

    /** `draft`, `published` or `hidden` (L200): hidden wins, whether or not it was published. */
    public function status(): string
    {
        return $this->hidden_at !== null ? 'hidden' : ($this->published_at !== null ? 'published' : 'draft');
    }

    /** @return array{name: ?string, mime: ?string, size: ?int}|null the attachment's own details, null without one */
    public function attachmentDetails(): ?array
    {
        return $this->attachment_path === null ? null
            : ['name' => $this->attachment_name, 'mime' => $this->attachment_mime, 'size' => $this->attachment_size];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }
}
