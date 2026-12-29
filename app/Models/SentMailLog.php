<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;

class SentMailLog extends Model
{
    use HasFactory, HasUuids;

    public const PURPOSE_ACCESS_LINK = 'Lien d\'accès au formulaire';

    public const PURPOSE_ACCESS_LINK_REMINDER = 'Relance du lien d\'accès (demande non enregistrée)';

    public const PURPOSE_NEW_SEASON_INVITATION = 'Invitation à la nouvelle saison';

    public const PURPOSE_CORRECTION_REQUEST = 'Demande de correction';

    public const PURPOSE_CORRECTION_REMINDER = 'Rappel de demande de correction';

    public const PURPOSE_FINAL_REJECTION = 'Refus définitif';

    public const PURPOSE_GIFT_CONFIRMATION = 'Confirmation de réception des cadeaux';

    public const PURPOSE_REQUEST_COMPLETE = 'Demande complète (cartes imprimées)';

    public const PURPOSE_USER_INVITATION = 'Invitation utilisateur';

    public const PURPOSE_EMAIL_CODE = 'Code de connexion';

    public const PURPOSE_ACCESS_LINK_FLOOD_ALERT = 'Alerte : demandes de liens bloquées';

    public const PURPOSE_ADDRESS_CHECK_ALERT = 'Alerte : adresses non vérifiées par la Poste';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'recipient_email',
        'purpose',
        'mailable_class',
        'sent_by_user_id',
        'sent_by_label',
    ];

    /**
     * Get the user who initiated the email sending.
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    /**
     * Mails of a purpose sent since a date, grouped by email (email_key, case-insensitive).
     *
     * @param  array<int, string>|null  $keys  Only these emails (lower case)
     */
    public static function sentSinceByEmail(string $purpose, CarbonInterface $since, ?array $keys = null): Builder
    {
        return self::query()
            ->selectRaw('LOWER(recipient_email) as email_key')
            ->where('purpose', $purpose)
            ->where('created_at', '>=', $since->copy()->startOfDay())
            ->when($keys !== null, fn ($query) => $query->whereIn(DB::raw('LOWER(recipient_email)'), $keys))
            ->groupByRaw('LOWER(recipient_email)');
    }

    public static function logQueuedMail(
        string $recipientEmail,
        string $purpose,
        Mailable $mailable,
        ?User $sender = null,
        ?string $senderLabel = null,
    ): void {
        self::create([
            'recipient_email' => $recipientEmail,
            'purpose' => $purpose,
            'mailable_class' => $mailable::class,
            'sent_by_user_id' => $sender?->id,
            'sent_by_label' => $senderLabel ?? $sender?->name,
        ]);
    }
}
