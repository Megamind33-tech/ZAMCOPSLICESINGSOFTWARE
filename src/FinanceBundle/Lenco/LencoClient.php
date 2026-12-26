<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\FinanceBundle\Lenco;

use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use function array_filter;
use function array_values;
use function is_array;
use function is_scalar;
use function rawurlencode;
use function sprintf;

/**
 * Lenco's API, version 2: https://lenco-api.readme.io/v2.0/reference
 */
final readonly class LencoClient
{
    private const string LIVE = 'https://api.lenco.co/access/v2';

    /** Lenco's documentation does not state this address, but it answers like the live one. */
    private const string SANDBOX = 'https://sandbox.lenco.co/access/v2';

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Asks the owner of the phone for money. They still have to approve it on the phone.
     *
     * @param string $amount in the main unit of the currency, e.g. "13.00"
     *
     * @throws LencoRefusal   nobody was asked for money
     * @throws LencoException it is not known whether anybody was
     */
    public function requestMobileMoney(PaymentMethod $method, string $reference, string $amount, string $phone, string $network): LencoCollection
    {
        [$code, $body] = $this->call($method, 'POST', '/collections/mobile-money', [
            'reference' => $reference,
            'amount' => (float) $amount,
            'phone' => $phone,
            'operator' => $network,
            'country' => 'zm',
        ]);

        if ($code >= 400 && $code < 500) {
            throw new LencoRefusal($this->text($body['message'] ?? null) ?? sprintf('Lenco answered %d.', $code));
        }

        return $this->collection($body, $code);
    }

    /**
     * @return LencoCollection|null null when Lenco does not know the reference
     *
     * @throws LencoException
     */
    public function find(PaymentMethod $method, string $reference): ?LencoCollection
    {
        [$code, $body] = $this->call($method, 'GET', '/collections/status/' . rawurlencode($reference));

        return $this->isUnknown($code, $body) ? null : $this->collection($body, $code);
    }

    /**
     * Sends money out of the account.
     *
     * @param array<string, scalar> $request
     *
     * @throws LencoRefusal   nothing was sent
     * @throws LencoException it is not known whether it was
     */
    public function transfer(PaymentMethod $method, string $path, array $request): LencoTransfer
    {
        [$code, $body] = $this->call($method, 'POST', $path, $request);

        if (($code >= 400 && $code < 500) || false === ($body['status'] ?? null)) {
            throw new LencoRefusal($this->text($body['message'] ?? null) ?? sprintf('Lenco answered %d.', $code));
        }

        return $this->sentMoney($body, $code);
    }

    /**
     * @return LencoTransfer|null null when Lenco does not know the reference
     *
     * @throws LencoException
     */
    public function findTransfer(PaymentMethod $method, string $reference): ?LencoTransfer
    {
        [$code, $body] = $this->call($method, 'GET', '/transfers/status/' . rawurlencode($reference));

        return $this->isUnknown($code, $body) ? null : $this->sentMoney($body, $code);
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws LencoException
     */
    public function accounts(PaymentMethod $method): array
    {
        [$code, $body] = $this->call($method, 'GET', '/accounts');

        if ($code >= 300 || ! is_array($body['data'] ?? null)) {
            throw new LencoException(sprintf('Lenco answered %d: %s', $code, $this->text($body['message'] ?? null) ?? 'no details'));
        }

        return array_values(array_filter($body['data'], is_array(...)));
    }

    /**
     * Whether Lenco does not know the reference asked about. Its documentation says 404; the live
     * service says so in words under another status.
     *
     * @param array<mixed> $body
     */
    private function isUnknown(int $code, array $body): bool
    {
        return Response::HTTP_NOT_FOUND === $code
            || ($code < 500 && false === ($body['status'] ?? null) && false !== stripos($this->text($body['message'] ?? null) ?? '', 'not found'));
    }

    /**
     * @param array<mixed> $body
     *
     * @throws LencoException
     */
    private function sentMoney(array $body, int $code): LencoTransfer
    {
        $data = $body['data'] ?? null;

        if ($code >= 300 || ! is_array($data) || null === $this->text($data['status'] ?? null)) {
            throw new LencoException(sprintf('Lenco answered %d: %s', $code, $this->text($body['message'] ?? null) ?? 'no details'));
        }

        return new LencoTransfer(
            (string) $this->text($data['status']),
            $this->text($data['lencoReference'] ?? null),
            $this->text($data['reasonForFailure'] ?? null),
        );
    }

    /**
     * @param array<string, scalar>|null $json
     *
     * @return array{int, array<mixed>}
     *
     * @throws LencoException
     */
    private function call(PaymentMethod $method, string $verb, string $path, ?array $json = null): array
    {
        $config = $method->getConfig() ?? [];

        try {
            $response = $this->httpClient->request($verb, (($config['sandbox'] ?? false) ? self::SANDBOX : self::LIVE) . $path, [
                'auth_bearer' => (string) ($config['api_token'] ?? ''),
                'timeout' => 15,
                'max_duration' => 30,
                'max_redirects' => 0,
            ] + (null === $json ? [] : ['json' => $json]));

            return [$response->getStatusCode(), $response->toArray(false)];
        } catch (ExceptionInterface $e) {
            throw new LencoException('Lenco could not be reached.', 0, $e);
        }
    }

    /**
     * @param array<mixed> $body
     *
     * @throws LencoException
     */
    private function collection(array $body, int $code): LencoCollection
    {
        $data = $body['data'] ?? null;

        if ($code >= 300 || ! is_array($data) || null === $this->text($data['reference'] ?? null) || null === $this->text($data['status'] ?? null)) {
            throw new LencoException(sprintf('Lenco answered %d: %s', $code, $this->text($body['message'] ?? null) ?? 'no details'));
        }

        return new LencoCollection(
            (string) $this->text($data['reference']),
            (string) $this->text($data['lencoReference'] ?? null),
            (string) $this->text($data['status']),
            (string) $this->text($data['amount'] ?? null),
            (string) $this->text($data['currency'] ?? null),
            $this->text($data['reasonForFailure'] ?? null),
        );
    }

    private function text(mixed $value): ?string
    {
        return is_scalar($value) && '' !== (string) $value ? (string) $value : null;
    }
}
