<?php

declare(strict_types=1);

namespace PhpOpcua\Client\ExtTransportPubSub\Security;

use PhpOpcua\Client\ExtTransportPubSub\Exception\PubSubSecurityException;
use SensitiveParameter;

/**
 * Group key provider backed by in-memory pre-shared keys.
 */
final readonly class StaticGroupKeyProvider implements GroupKeyProviderInterface
{
    /**
     * @param string $signingKey
     * @param string $encryptingKey
     * @param string $keyNonce
     * @param int $tokenId
     *
     * @throws PubSubSecurityException If the signing key is empty.
     */
    public function __construct(
        #[SensitiveParameter]
        private string $signingKey,
        #[SensitiveParameter]
        private string $encryptingKey,
        private string $keyNonce,
        private int $tokenId = 1,
    ) {
        if ($signingKey === '') {
            throw new PubSubSecurityException('StaticGroupKeyProvider: the signing key must not be empty');
        }
    }

    /**
     * @return string
     */
    public function signingKey(): string
    {
        return $this->signingKey;
    }

    /**
     * @return string
     */
    public function encryptingKey(): string
    {
        return $this->encryptingKey;
    }

    /**
     * @return string
     */
    public function keyNonce(): string
    {
        return $this->keyNonce;
    }

    /**
     * @return int
     */
    public function tokenId(): int
    {
        return $this->tokenId;
    }

    /**
     * @return void
     */
    public function refresh(): void
    {
    }
}
