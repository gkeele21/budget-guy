<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RecurringPostEarlyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Budget $budget;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 12:00:00');

        $this->user = User::factory()->create();
        $this->budget = Budget::create(['name' => 'Test', 'owner_id' => $this->user->id, 'start_month' => '2026-01']);
        $this->budget->users()->attach($this->user->id, ['role' => 'owner']);
        $this->user->forceFill(['current_budget_id' => $this->budget->id])->save();
    }

    private function account(string $name): Account
    {
        return Account::create([
            'budget_id' => $this->budget->id, 'name' => $name, 'type' => 'checking',
            'starting_balance' => 0, 'sort_order' => 0,
        ]);
    }

    private function recurring(array $overrides = []): RecurringTransaction
    {
        return RecurringTransaction::create(array_merge([
            'budget_id' => $this->budget->id, 'account_id' => $this->account('Checking')->id,
            'amount' => -329.50, 'type' => 'expense', 'frequency' => 'monthly',
            'categories' => [
                ['category_id' => null, 'amount' => '-202.11'],
                ['category_id' => null, 'amount' => '-127.39'],
            ],
            'next_date' => '2026-12-27', 'is_active' => true,
        ], $overrides));
    }

    private function postEarly(RecurringTransaction $r, string $date = '2026-12-18', string $due = '2026-12-27')
    {
        return $this->actingAs($this->user)->post(route('recurring.post-early', $r), ['date' => $date, 'due_date' => $due]);
    }

    public function test_uses_charge_date_but_keeps_the_schedule(): void
    {
        $r = $this->recurring();

        $response = $this->postEarly($r);

        $tx = Transaction::sole();
        $response->assertRedirect(route('transactions.edit', $tx))
            ->assertSessionHas('posted_early', ['next_due' => '2027-01-27']);
        $this->assertSame('2026-12-18', $tx->date->format('Y-m-d'));
        $this->assertEquals(-329.50, $tx->amount);
        $this->assertSame($r->id, $tx->recurring_id);
        $this->assertCount(2, $tx->splits);
        $this->assertSame('2027-01-27', $r->fresh()->next_date->format('Y-m-d'));
    }

    public function test_double_submit_only_posts_once(): void
    {
        $r = $this->recurring();
        $this->postEarly($r);
        $this->postEarly($r)->assertSessionHasErrors('date');

        $this->assertSame(1, Transaction::count());
        $this->assertSame('2027-01-27', $r->fresh()->next_date->format('Y-m-d'));
    }

    public function test_transfer_posts_both_sides_on_the_charge_date(): void
    {
        $r = $this->recurring(['type' => 'transfer', 'amount' => 50, 'categories' => null, 'to_account_id' => $this->account('Savings')->id]);
        $this->postEarly($r);

        $this->assertSame(2, Transaction::count());
        $this->assertTrue(Transaction::all()->every(fn ($t) => $t->date->format('Y-m-d') === '2026-12-18'));
    }

    public function test_last_occurrence_ends_the_schedule(): void
    {
        $r = $this->recurring(['end_date' => '2026-12-31']);
        $this->postEarly($r)->assertSessionHas('posted_early', ['next_due' => null]);

        $this->assertFalse($r->fresh()->is_active);
    }

    public function test_rejects_future_charge_dates_inactive_items_and_other_budgets(): void
    {
        $this->postEarly($this->recurring(), '2026-12-26')->assertSessionHasErrors('date');
        $this->postEarly($this->recurring(['is_active' => false]))->assertSessionHasErrors('date');

        $other = Budget::create(['name' => 'Other', 'owner_id' => User::factory()->create()->id, 'start_month' => '2026-01']);
        $this->postEarly($this->recurring(['budget_id' => $other->id]))->assertForbidden();

        $this->assertSame(0, Transaction::count());
    }

    public function test_posting_a_due_item_still_uses_its_due_date(): void
    {
        $r = $this->recurring(['next_date' => '2026-12-20']);
        $this->actingAs($this->user)->post(route('recurring.post', $r))->assertRedirect(route('transactions.index'));

        $this->assertSame('2026-12-20', Transaction::sole()->date->format('Y-m-d'));
        $this->assertSame('2027-01-20', $r->fresh()->next_date->format('Y-m-d'));
    }
}
