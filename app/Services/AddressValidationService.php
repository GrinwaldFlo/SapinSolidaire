<?php

namespace App\Services;

use App\Mail\AddressCheckUnavailableAlertMail;
use App\Models\SentMailLog;
use App\Support\LocalTime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AddressValidationService
{
    public const ALERT_KEY = 'swiss-post:unavailable-alert';

    /** The administrators are alerted at most once in this period. */
    public const ALERT_INTERVAL_HOURS = 24;

    /** Why the last call gave no usable answer (shown to the administrators, no family data), null when it did. */
    protected ?string $failureReason = null;

    /** The last call got no answer from the service (network, credentials, service error or not configured). */
    protected bool $unavailable = false;

    protected ?string $apiUser;

    protected ?string $apiPassword;

    protected string $apiUrl = 'https://webservices.post.ch:17023/IN_SYNSYN_EXT/REST/v1/';

    public function __construct()
    {
        $this->apiUser = config('services.swisspost.api_user');
        $this->apiPassword = config('services.swisspost.api_psw');
    }

    /**
     * Validate a Swiss address.
     *
     * @return array{Valide: bool, Message: string, FormatedAddress: array}
     */
    public function validate(string $streetname, string $houseNo, string $zipcode, string $townname): array
    {
        $streetname = trim($streetname);
        $houseNo = trim($houseNo);
        $zipcode = trim($zipcode);
        $townname = trim($townname);

        if (empty($streetname) || empty($houseNo) || empty($zipcode) || empty($townname)) {
            return ['Valide' => false, 'Message' => "Merci de remplir tous les champs de l'adresse", 'FormatedAddress' => []];
        }

        $verification = $this->buildingverification4($streetname, $houseNo, $zipcode, $townname);
        Log::debug('Swiss Post buildingverification4 result', ['verification' => $verification]);
        if (empty($verification)) {
            $this->alertAdministrators();

            return ['Valide' => true, 'Message' => '', 'FormatedAddress' => []];
        }

        if ($verification['PSTAT'] == 1 || $verification['PSTAT'] == 2) {
            return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];
        }

        if ($verification['PSTAT'] >= 6 || $verification['PSTAT'] == 4) {
            return ['Valide' => false, 'Message' => 'Adresse invalide, merci de la contrôler', 'FormatedAddress' => $verification];
        }

        if ($zipcode != $verification['ZipCode']) {
            return ['Valide' => false, 'Message' => 'Code postal erroné', 'FormatedAddress' => $verification];
        }

        /* Disabled for now
                if (!str_contains($verification["TownName"], $townname))
                    return ['Valide' => false, 'Message' => 'Ville erronée', 'FormatedAddress' => $verification];*/

        return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];
    }

    /**
     * Validate a Swiss town. Accepted when the service is unavailable, with a message unless it is not configured.
     *
     * @return array{Valide: bool, Message: string, FormatedAddress: array}
     */
    public function validateTown(string $townname): array
    {
        $townname = trim($townname);

        if (empty($townname)) {
            return ['Valide' => false, 'Message' => 'Merci de remplir la ville', 'FormatedAddress' => []];
        }

        // Service already found unavailable: not called again for each of the next towns (10 seconds each)
        if ($this->unavailable) {
            return $this->uncheckedTown();
        }

        $verification = $this->buildingverification4('', '', '', $townname);
        Log::debug('Swiss Post buildingverification4 result', ['verification' => $verification]);
        if ($this->unavailable) {
            return $this->uncheckedTown();
        }

        if (empty($verification)) {
            return ['Valide' => false, 'Message' => 'Erreur de réception', 'FormatedAddress' => []];
        }

        // TODO Fix needed
        return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];

        if ($verification['PSTAT'] == 1 || $verification['PSTAT'] == 2) {
            return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];
        }

        if ($verification['PSTAT'] == 6) {
            return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];
        }

        if ($verification['PSTAT'] >= 6 || $verification['PSTAT'] == 4) {
            return ['Valide' => false, 'Message' => "Ville $townname invalide", 'FormatedAddress' => $verification];
        }

        return ['Valide' => true, 'Message' => '', 'FormatedAddress' => $verification];
    }

    /**
     * @return array{Valide: bool, Message: string, FormatedAddress: array}
     */
    protected function uncheckedTown(): array
    {
        $message = $this->failureReason === null ? '' : "Communes non vérifiées auprès de la Poste : {$this->failureReason}.";

        return ['Valide' => true, 'Message' => $message, 'FormatedAddress' => []];
    }

    /**
     * Full house number of a verified address: Swiss Post returns the number
     * and its addition (e.g. 24 + A) in separate fields.
     */
    public static function formattedHouseNo(array $verification): ?string
    {
        $houseNo = trim((string) ($verification['HouseNo'] ?? ''));
        if ($houseNo === '') {
            return null;
        }

        return $houseNo.trim((string) ($verification['HouseNoAddition'] ?? ''));
    }

    /**
     * Raw Swiss Post building verification call.
     */
    public function buildingverification4(string $streetname, string $houseNo, string $zipcode, string $townname): array
    {
        $this->failureReason = null;
        $this->unavailable = false;

        // The service is optional: without credentials, addresses are not checked
        if (blank($this->apiUser) || blank($this->apiPassword)) {
            $this->unavailable = true;

            return [];
        }

        try {
            $response = Http::withBasicAuth($this->apiUser, $this->apiPassword)
                ->timeout(10)
                ->get($this->apiUrl.'buildingverification4', [
                    'streetname' => $streetname,
                    'houseNo' => $houseNo,
                    'zipcode' => $zipcode,
                    'townname' => $townname,
                ]);

            if ($response->failed()) {
                $this->unavailable = true;
                $this->failureReason = $this->httpFailureReason($response->status());
                Log::warning('Swiss Post buildingverification4 API error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'query' => [
                        'streetname' => $streetname,
                        'houseNo' => $houseNo,
                        'zipcode' => $zipcode,
                        'townname' => $townname,
                    ],
                ]);
            }

            $data = $response->json() ?? [];

            $verification = $data['QueryBuildingVerification4Result']['BuildingVerificationData'] ?? [];
            if (empty($verification)) {
                $this->failureReason ??= 'réponse inattendue du service';
            }

            return $verification;
        } catch (\Exception $e) {
            $this->unavailable = true;
            $this->failureReason = $this->connectionFailureReason($e);
            Log::warning('Swiss Post buildingverification4 API exception', [
                'message' => $e->getMessage(),
                'query' => [
                    'streetname' => $streetname,
                    'houseNo' => $houseNo,
                    'zipcode' => $zipcode,
                    'townname' => $townname,
                ],
            ]);

            return [];
        }
    }

    /**
     * Tell the administrators that addresses are accepted unchecked. Never blocks the family.
     */
    protected function alertAdministrators(): void
    {
        if ($this->failureReason === null) {
            return;
        }

        try {
            // Cache::add is atomic: one alert per period, whatever the number of families
            if (! Cache::add(self::ALERT_KEY, true, now()->addHours(self::ALERT_INTERVAL_HOURS))) {
                return;
            }

            $reason = $this->failureReason;
            $failedAt = LocalTime::format(now());

            try {
                app(AdministratorMailer::class)->queueAlert(
                    fn () => new AddressCheckUnavailableAlertMail($reason, $failedAt, self::ALERT_INTERVAL_HOURS),
                    SentMailLog::PURPOSE_ADDRESS_CHECK_ALERT,
                );
            } catch (\Throwable $e) {
                // Not sent: the next failure tries again
                Cache::forget(self::ALERT_KEY);

                throw $e;
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function httpFailureReason(int $status): string
    {
        return in_array($status, [401, 403], true)
            ? "identifiants de la Poste refusés (HTTP {$status})"
            : "erreur du service de la Poste (HTTP {$status})";
    }

    /**
     * The exception message is never shown: it contains the requested address.
     */
    protected function connectionFailureReason(\Exception $e): string
    {
        return preg_match('/cURL error (35|51|58|60|77)\b/', $e->getMessage()) === 1
            ? 'connexion sécurisée refusée (certificat)'
            : 'service injoignable';
    }
}
