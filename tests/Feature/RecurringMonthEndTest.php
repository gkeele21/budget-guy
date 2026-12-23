<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\RecurringTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringMonthEndTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private function recurring(string $nextDate, string $frequency = 'monthly'): RecurringTransaction
    {
        $this->user = User::factory()->create();
        $budget = Budget::create(['name' => 'Test', 'owner_id' => $this->user->id, 'start_month' => '2026-01']);
        $budget->users()->attach($this->user->id, ['role' => 'owner']);
        $this->user->forceFill(['current_budget_id' => $budget->id])->save();
        $account = Account::create([
            'budget_id' => $budget->id, 'name' => 'Checking', 'type' => 'checking',
            'starting_balance' => 0, 'sort_order' => 0,
        ]);

        return RecurringTransaction::create([
            'budget_id' => $budget->id, 'account_id' => $account->id, 'amount' => 30, 'type' => 'income',
            'frequency' => $frequency, 'next_date' => $nextDate, 'is_active' => true,
        ]);
    }

    /** Post repeatedly through the app and collect each new due date. */
    private function postTimes(RecurringTransaction $r, int $times): array
    {
        $dates = [];
        for ($i = 0; $i < $times; $i++) {
            $this->travelTo($r->next_date->copy()->addHours(12));
            $this->actingAs($this->user)->post(route('recurring.post', $r))->assertRedirect();
            $dates[] = $r->refresh()->next_date->format('Y-m-d');
        }

        return $dates;
    }

    private function save(RecurringTransaction $r, array $overrides): void
    {
        $this->actingAs($this->user)->put(route('recurring.update', $r), array_merge([
            'type' => 'income', 'amount' => 30, 'account_id' => $r->account_id,
            'frequency' => $r->frequency, 'next_date' => $r->next_date->format('Y-m-d'),
        ], $overrides))->assertSessionHasNoErrors();
        $r->refresh();
    }

    public function test_31st_follows_the_end_of_each_month(): void
    {
        $this->assertSame(
            ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'],
            $this->postTimes($this->recurring('2026-12-31'), 5)
        );
    }

    public function test_30th_returns_to_the_30th_after_february(): void
    {
        $this->assertSame(['2027-02-28', '2027-03-30'], $this->postTimes($this->recurring('2027-01-30'), 2));
    }

    public function test_leap_years(): void
    {
        $this->assertSame(['2028-02-29', '2028-03-31'], $this->postTimes($this->recurring('2028-01-31'), 2));
    }

    public function test_yearly_leap_day_returns_to_the_29th(): void
    {
        $this->assertSame(
            ['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'],
            $this->postTimes($this->recurring('2028-02-29', 'yearly'), 4)
        );
    }

    public function test_editing_the_amount_in_february_keeps_the_intended_day(): void
    {
        $r = $this->recurring('2027-01-31');
        $this->postTimes($r, 1);
        $this->save($r, ['amount' => 45]);

        $this->assertSame(['2027-03-31'], $this->postTimes($r, 1));
    }

    public function test_editing_the_date_changes_the_intended_day(): void
    {
        $r = $this->recurring('2027-01-31');
        $this->save($r, ['next_date' => '2027-01-15']);

        $this->assertSame(['2027-02-15'], $this->postTimes($r, 1));
    }
}
