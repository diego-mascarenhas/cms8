<?php

namespace Tests\Unit\Support;

use App\Support\BillingUpdateError;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Stripe\Exception\InvalidRequestException;
use Tests\TestCase;

#[CoversClass(BillingUpdateError::class)]
class BillingUpdateErrorTest extends TestCase
{
    public function test_stripe_phone_error_names_whatsapp(): void
    {
        $failure = BillingUpdateError::fromThrowable($this->stripeError(
            'Invalid phone number: +54911',
            [
                'type' => 'invalid_request_error',
                'code' => 'parameter_invalid',
                'param' => 'phone',
                'message' => 'Invalid phone number: +54911',
            ],
        ));

        $this->assertSame(BillingUpdateError::invalidPhone(), $failure['message']);
        $this->assertSame([BillingUpdateError::invalidPhone()], $failure['errors']['phone']);
        $this->assertStringNotContainsString('req_id', $failure['message']);
        $this->assertStringNotContainsString('Server Error', $failure['message']);
    }

    public function test_stripe_cuit_error_names_the_tax_id(): void
    {
        $failure = BillingUpdateError::fromThrowable($this->stripeError(
            'Invalid value for ar_cuit.',
            [
                'type' => 'invalid_request_error',
                'code' => 'tax_id_invalid',
                'message' => 'Invalid value for ar_cuit.',
            ],
        ), 'tax_id');

        $this->assertSame(
            'Stripe no aceptó el CUIT. Revisá que tenga 11 dígitos y que el verificador sea correcto.',
            $failure['message'],
        );
        $this->assertArrayHasKey('tax_id', $failure['errors']);
    }

    public function test_opaque_exception_does_not_say_server_error(): void
    {
        $failure = BillingUpdateError::fromThrowable(new RuntimeException('Server Error'));

        $this->assertSame(BillingUpdateError::opaqueMessage(), $failure['message']);
        $this->assertSame([], $failure['errors']);
    }

    public function test_database_error_hides_sql(): void
    {
        $failure = BillingUpdateError::fromThrowable(new QueryException(
            'pgsql',
            'update "users" set "phone" = ?',
            ['5491166777147'],
            new \PDOException('SQLSTATE[22003]: Numeric value out of range'),
        ));

        $this->assertSame(BillingUpdateError::opaqueMessage(), $failure['message']);
        $this->assertStringNotContainsString('SQLSTATE', $failure['message']);
        $this->assertStringNotContainsString('users', $failure['message']);
    }

    public function test_country_tax_hint_is_specific(): void
    {
        $this->assertStringContainsString('CUIT', BillingUpdateError::taxIdForCountry('AR'));
        $this->assertStringContainsString('RFC', BillingUpdateError::taxIdForCountry('mx'));
        $this->assertTrue(BillingUpdateError::isDialable('+5491166777147'));
        $this->assertFalse(BillingUpdateError::isDialable('+5412'));
    }

    /**
     * @param  array<string, string>  $error
     */
    private function stripeError(string $message, array $error): InvalidRequestException
    {
        return InvalidRequestException::factory($message, 400, null, [
            'error' => $error,
        ]);
    }
}
