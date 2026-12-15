<?php

namespace App\Support\Cbms;

use Closure;
use JsonSerializable;
use SensitiveParameter;
use Stringable;

/**
 * Per-company CBMS login. The password is held inside a closure so that
 * var_export, serialize, json_encode, print_r and var_dump never reveal it;
 * read it only through password() at the moment of the request.
 */
final readonly class CbmsCredentials implements JsonSerializable, Stringable
{
    private Closure $passwordResolver;

    public function __construct(
        public string $username,
        #[SensitiveParameter] string $password,
        public string $sellerPan,
        public ?string $baseUrl = null,
    ) {
        $this->passwordResolver = static fn (): string => $password;
    }

    public function password(): string
    {
        return ($this->passwordResolver)();
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->redacted();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return $this->redacted();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->redacted();
    }

    public function __toString(): string
    {
        return 'CbmsCredentials(username='.$this->username.', sellerPan='.$this->sellerPan.', password=[redacted])';
    }

    /**
     * @return array<string, mixed>
     */
    private function redacted(): array
    {
        return [
            'username' => $this->username,
            'password' => '[redacted]',
            'sellerPan' => $this->sellerPan,
            'baseUrl' => $this->baseUrl,
        ];
    }
}
