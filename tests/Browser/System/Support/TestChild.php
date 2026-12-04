<?php

namespace Tests\Browser\System\Support;

use App\Models\Child;

/**
 * Child entered by a test family in the form.
 */
final class TestChild
{
    public function __construct(
        public readonly string $firstName,
        public readonly string $gender,
        public readonly int $birthYear,
        public readonly string $gift,
        public readonly ?int $height = null,
        public readonly ?string $shoeSize = null,
    ) {
        //
    }

    /**
     * Child aged $age at the end of the current year.
     */
    public static function aged(string $firstName, string $gender, int $age, string $gift, ?int $height = null, ?string $shoeSize = null): self
    {
        return new self($firstName, $gender, (int) now()->format('Y') - $age, $gift, $height, $shoeSize);
    }

    public static function girl(string $firstName, int $age, string $gift, ?int $height = null, ?string $shoeSize = null): self
    {
        return self::aged($firstName, Child::GENDER_GIRL, $age, $gift, $height, $shoeSize);
    }

    public static function boy(string $firstName, int $age, string $gift, ?int $height = null, ?string $shoeSize = null): self
    {
        return self::aged($firstName, Child::GENDER_BOY, $age, $gift, $height, $shoeSize);
    }
}
