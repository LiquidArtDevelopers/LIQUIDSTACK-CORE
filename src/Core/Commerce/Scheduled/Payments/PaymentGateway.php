<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

/** Amounts in minor units. Only authenticated provider evidence may reach the inventory. */
interface PaymentGateway
{
    public function mode(): string;
    public function createAccount(string $tenant): string;
    public function status(): array;
    public function onboarding(string $returnUrl, string $refreshUrl): string;
    public function managementSession(): array;
    public function intent(string $holdId, int $amount, string $currency, int $expiresAt): array;
    public function retrieve(string $intentId): array;
    public function capture(string $intentId, ?array $hold = null): array;
    public function cancel(string $intentId, ?array $hold = null): array;
    public function refund(string $intentId, ?array $hold = null): array;
    public function refundStatus(string $refundId, array $hold): array;
    public function webhook(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $signature): array;
}
