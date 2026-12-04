<?php

namespace Tests\Browser\System\Support;

use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Services\PhoneValidationService;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;

/**
 * Family entered by the tests. Its email uses the test domain, so the cleanup removes it.
 * Addresses are real public buildings: the form checks them with the Swiss Post API.
 */
final class TestFamily
{
    /**
     * @param  array<int, TestChild>  $children
     */
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $streetName,
        public readonly string $houseNo,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly string $phone,
        public readonly array $children,
        public readonly bool $anonymous = false,
    ) {
        //
    }

    /**
     * @param  string  $key  Unique part of the email address, e.g. "nominal-alpha"
     * @param  array<int, TestChild>  $children
     */
    public static function make(string $key, string $firstName, string $lastName, array $children, bool $anonymous = false, int $address = 0): self
    {
        $addresses = [
            ['Place Pestalozzi', '1', '1400', 'Yverdon-les-Bains'],
            ['Rue de la Plaine', '1', '1400', 'Yverdon-les-Bains'],
        ];
        [$street, $houseNo, $postalCode, $city] = $addresses[$address % count($addresses)];

        return new self(
            email: $key.'@'.config('system_tests.email_domain'),
            firstName: $firstName,
            lastName: $lastName,
            streetName: $street,
            houseNo: $houseNo,
            postalCode: $postalCode,
            city: $city,
            phone: '079 123 45 '.str_pad((string) (crc32($key) % 100), 2, '0', STR_PAD_LEFT),
            children: $children,
            anonymous: $anonymous,
        );
    }

    /**
     * Arrange the family and its request directly in the database (scenarios testing a later step).
     * The step is noted on the report.
     */
    public function createInDatabase(Season $season, string $requestStatus, string $childStatus, ?string $comment = null): GiftRequest
    {
        $family = Family::updateOrCreate(['email' => $this->email], [
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'street_name' => $this->streetName,
            'house_no' => $this->houseNo,
            'postal_code' => $this->postalCode,
            'city' => $this->city,
            'phone' => app(PhoneValidationService::class)->formatE164($this->phone),
        ]);

        $request = GiftRequest::create([
            'family_id' => $family->id,
            'season_id' => $season->id,
            'status' => $requestStatus,
            'status_changed_at' => now(),
            'rejection_comment' => $comment,
            'proof_of_habitation_path' => Storage::disk('local')->putFile('proof-of-habitation', new File(FamilyActor::PROOF_FILE)),
        ]);

        foreach ($this->children as $index => $child) {
            Child::create([
                'gift_request_id' => $request->id,
                'first_name' => $child->firstName,
                'gender' => $child->gender,
                'anonymous' => $this->anonymous,
                'birth_year' => $child->birthYear,
                'height' => $child->height,
                'gift' => $child->gift,
                'shoe_size' => $child->shoeSize,
                'status' => $childStatus,
                'status_changed_at' => now(),
                // Validation order = print order
                'validated_at' => $childStatus === Child::STATUS_VALIDATED ? now()->addSeconds($index) : null,
            ]);
        }

        Scenario::current()?->note("Famille {$this->fullName()} préparée directement en base (demande « {$requestStatus} », enfants « {$childStatus} »).");

        return $request->load('children');
    }

    public function fullName(): string
    {
        return "{$this->firstName} {$this->lastName}";
    }

    public function model(): ?Family
    {
        return Family::where('email', $this->email)->first();
    }

    public function request(?Season $season = null): ?GiftRequest
    {
        $season ??= Season::getActive();

        return $this->model()?->giftRequests()->where('season_id', $season?->id)->with('children')->first();
    }
}
