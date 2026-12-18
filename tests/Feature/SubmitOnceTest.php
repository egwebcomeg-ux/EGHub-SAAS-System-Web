<?php

namespace Tests\Feature;

use App\Http\Middleware\SubmitOnce;
use App\Models\Expense;
use Tests\TenantTestCase;

/** A dashboard form carries a one-time key: the same key sent again saves nothing, a form sent back with errors may be sent again. */
class SubmitOnceTest extends TenantTestCase
{
    public function test_the_same_form_sent_twice_is_saved_once(): void
    {
        $a = $this->restaurant('cafe-a', 'pro');
        $expense = ['category' => array_key_first(Expense::CATEGORIES), 'amount' => 150, 'spent_on' => '2026-12-11'];
        $this->actingAs($this->owner($a));

        $this->get($this->dashUrl('/expenses'))->assertOk()->assertSee(SubmitOnce::FIELD, false);

        // a double tap or the back button: the same key
        $this->post($this->dashUrl('/expenses'), $expense + [SubmitOnce::FIELD => 'key-1'])->assertSessionHasNoErrors();
        $this->post($this->dashUrl('/expenses'), $expense + [SubmitOnce::FIELD => 'key-1'])->assertSessionHasErrors('once');
        $this->assertSame(1, $this->as($a, fn () => Expense::query()->count()));

        // a form sent back with errors keeps its key usable once corrected
        $this->post($this->dashUrl('/expenses'), ['amount' => 0] + $expense + [SubmitOnce::FIELD => 'key-2'])->assertSessionHasErrors('amount');
        $this->post($this->dashUrl('/expenses'), $expense + [SubmitOnce::FIELD => 'key-2'])->assertSessionHasNoErrors();
        // a new form, and a request without a key, are saved as before
        $this->post($this->dashUrl('/expenses'), $expense + [SubmitOnce::FIELD => 'key-3'])->assertSessionHasNoErrors();
        $this->post($this->dashUrl('/expenses'), $expense)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->as($a, fn () => Expense::query()->count()));
    }
}
