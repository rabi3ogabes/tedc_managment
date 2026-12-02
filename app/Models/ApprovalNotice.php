<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who was told (or could not be told) when a group's people were approved; see App\Services\Notifications\ApprovalNotices. */
#[Fillable(['program_id', 'group_id', 'role', 'subject_key', 'user_id', 'name_ar', 'name_en', 'notification_id', 'outcome', 'digest_id', 'meta'])]
class ApprovalNotice extends Model
{
    use HasUuids;

    public const TRAINEE = 'trainee';

    public const TRAINER = 'trainer';

    public const SUPERVISOR = 'supervisor';

    /** A notification was written for the person. */
    public const NOTIFIED = 'notified';

    /** The person has no active account on the platform, so nothing could be written for them. */
    public const NO_ACCOUNT = 'no_account';

    /** The notice is switched off (its template, or a delivery rule), so nothing was written. */
    public const SWITCHED_OFF = 'switched_off';

    protected $casts = ['meta' => 'array'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(TrainingGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
