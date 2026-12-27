<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * Software passkey (ES256 key pair) answering the WebAuthn options of the server as a browser would.
 */
final class FakeAuthenticator
{
    private const USER_PRESENT = 0x01;

    private const USER_VERIFIED = 0x04;

    private const ATTESTED_CREDENTIAL = 0x40;

    private readonly \OpenSSLAsymmetricKey $key;

    private readonly string $credentialId;

    private string $userHandle = '';

    private int $counter = 0;

    /**
     * @param  bool  $verifiesUser  False for a device that only asks for a tap, without PIN nor biometrics
     */
    public function __construct(private readonly string $origin, private readonly bool $verifiesUser = true)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialId = random_bytes(32);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function register(array $options): array
    {
        $this->userHandle = $options['user']['id'];
        $point = openssl_pkey_get_details($this->key)['ec'];

        $publicKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($point['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($point['y'], 32, "\0", STR_PAD_LEFT)));

        $authenticatorData = $this->authenticatorData($options['rp']['id'], self::ATTESTED_CREDENTIAL)
            .str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$publicKey;

        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authenticatorData));

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function verify(array $options): array
    {
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authenticatorData = $this->authenticatorData($options['rpId']);
        openssl_sign($authenticatorData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => $this->userHandle,
        ]);
    }

    /**
     * @param  array<string, string>  $response
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        $id = Base64UrlSafe::encodeUnpadded($this->credentialId);

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response, 'clientExtensionResults' => []];
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    private function authenticatorData(string $relyingPartyId, int $flags = 0): string
    {
        $flags |= self::USER_PRESENT | ($this->verifiesUser ? self::USER_VERIFIED : 0);

        return hash('sha256', $relyingPartyId, true).chr($flags).pack('N', ++$this->counter);
    }
}
