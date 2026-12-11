<?php

namespace Tests\Feature;

use App\Services\People\PeopleService;
use App\Services\People\PersonFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NumberFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function check(string $field, string $value, array $current = []): mixed
    {
        $spec = [$field => PersonFields::personFlat()[$field]];

        return app(PeopleService::class)->validate($spec, [$field => $value], 1, $current)[$field];
    }

    public function test_numbers_take_digits_of_the_exact_length_and_old_values_stay_savable(): void
    {
        $this->assertSame('01234567890', $this->check('national_number', '٠١٢٣٤٥٦٧٨٩٠'));
        $this->assertSame('0944123456', $this->check('mobile', '0944 123-456'));
        $this->assertSame('123/old', $this->check('mobile', '123/old', ['mobile' => '123/old']));
        foreach ([['national_number', '123'], ['mobile', '09441234'], ['home_phone', '011abc4567']] as [$field, $value]) {
            try {
                $this->check($field, $value);
                $this->fail("$field accepted $value");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
    }
}
