<?php

namespace Tests\Unit;

use App\Models\VirtualCard;
use App\Services\PayVesselService;
use App\Services\VirtualCardProviderService;
use PHPUnit\Framework\TestCase;

class VirtualCardProviderServiceTest extends TestCase
{
    public function test_sensitive_provider_data_is_removed_recursively(): void
    {
        $service = new VirtualCardProviderService($this->createMock(PayVesselService::class));

        $sanitized = $service->sanitizedProviderData([
            'id' => 'card-1',
            'pan' => '4111111111111111',
            'customer' => [
                'name' => 'Ada Example',
                'bvn' => '12345678901',
                'credentials' => ['cvv' => '123', 'status' => 'active'],
            ],
        ]);

        $this->assertSame([
            'id' => 'card-1',
            'customer' => [
                'name' => 'Ada Example',
                'credentials' => ['status' => 'active'],
            ],
        ], $sanitized);
    }

    public function test_payvessel_secure_details_are_normalized(): void
    {
        $payVessel = $this->createMock(PayVesselService::class);
        $payVessel->expects($this->once())
            ->method('card')
            ->with('provider-card-1')
            ->willReturn([
                'data' => [
                    'card' => [
                        'id' => 'provider-card-1',
                        'card_number' => '4111111111111234',
                        'cvv' => '987',
                        'expiry' => '08/29',
                        'available_balance' => '20.50',
                        'status' => 'ACTIVE',
                    ],
                ],
            ]);

        $card = new VirtualCard();
        $card->card_id = 'provider-card-1';
        $card->provider = 'PAYVESSEL';
        $card->brand = 'VISA';
        $card->currency = 'USD';

        $details = (new VirtualCardProviderService($payVessel))->secureDetails($card);

        $this->assertSame('4111111111111234', $details['pan']);
        $this->assertSame('987', $details['cvv']);
        $this->assertSame('08', $details['expiry_month']);
        $this->assertSame('29', $details['expiry_year']);
        $this->assertSame(20.5, $details['balance']);
        $this->assertSame('active', $details['status']);
    }

    public function test_provider_capabilities_do_not_claim_unsupported_controls(): void
    {
        $service = new VirtualCardProviderService($this->createMock(PayVesselService::class));

        $payVessel = $service->capabilities('PAYVESSEL');
        $blochq = $service->capabilities('BLOCHQ');

        $this->assertFalse($payVessel['terminate']);
        $this->assertTrue($blochq['terminate']);
        $this->assertFalse($blochq['spending_limits']);
        $this->assertFalse($blochq['online_payments']);
        $this->assertFalse($blochq['contactless_payments']);
        $this->assertFalse($blochq['provider_transactions']);
    }
}
