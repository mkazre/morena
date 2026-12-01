<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sales and rentals books are separate: the same account code may exist once in each. */
class AccountCodesPerBookTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_code_can_be_added_to_each_book_but_not_twice_in_one(): void
    {
        $this->seedReference();
        $this->actingAs($this->makeUser('admin'));
        $acc = ['code' => '7777', 'name' => 'Accommodation', 'type' => 'expense', 'subtype' => 'operating_expense'];
        $this->postJson('/api/v1/finance/accounts', $acc)->assertSuccessful();
        $this->postJson('/api/v1/finance/accounts', $acc, ['X-Book' => 'rentals'])->assertSuccessful();
        $this->postJson('/api/v1/finance/accounts', $acc, ['X-Book' => 'rentals'])->assertUnprocessable();
        $this->postJson('/api/v1/finance/accounts', $acc)->assertUnprocessable();
    }
}
