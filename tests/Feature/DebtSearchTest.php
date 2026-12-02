<?php

use App\Models\Category;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\Source;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Passport\Passport;

/*
 * The debts in the search over all the months (phase 3.10b): the debts and the expenses that pay them are one type, `debts`.
 */

function debtSearch($test, string $query = ""): array {
  return $test->getJson("/search" . ($query === "" ? "" : "?$query"))->assertOk()->json("data");
}

beforeEach(function () {
  config(["expenses.balance_start" => "2026-09-01"]);
  Carbon::setTestNow("2026-12-01");

  $this->user = User::factory()->create();
  $this->bank = Source::factory()->for($this->user)->create(["name" => "bank"]);
  $this->tech = Category::factory()->for($this->user)->create(["name" => "Tech", "alias" => "💻"]);

  $this->debt = Debt::factory()->for($this->user)->of("Larry", 15571.35, "2026-11-10")->create(["description" => "rx 9070 xt", "category_id" => $this->tech->id]);
  $this->payment = Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "description" => "PAGO 1/6", "category_id" => $this->tech->id, "debt_id" => $this->debt->id]);
  $this->plain = Expense::factory()->for($this->bank)->on("2026-11-28")->create(["amount" => 100, "description" => "tacos"]);

  Passport::actingAs($this->user);
});

afterEach(fn () => Carbon::setTestNow());

it("gives a debt as a row of its own, without a source, in the month of its date, with what is paid and left", function () {
  $rows = collect(debtSearch($this, "type=debts"))->keyBy("type");

  expect($rows["debt"])->toMatchArray([
    "id" => $this->debt->id, "date" => "2026-11-10", "description" => "rx 9070 xt", "amount" => 15571.35, "currency" => "MXN",
    "category_id" => $this->tech->id, "category_name" => "Tech", "source_id" => null, "source_name" => null, "instalments" => null,
    "person" => "Larry", "debt_id" => $this->debt->id, "period" => "2026-11", "paid" => 2495.23, "pending" => 13076.12,
  ]);
});

it("gives the expenses that pay a debt with its id and the person, and the debt type covers both", function () {
  $rows = collect(debtSearch($this, "type=debts"));
  $payment = $rows->firstWhere("type", "expense");

  expect($rows)->toHaveCount(2)
    ->and($payment)->toMatchArray(["id" => $this->payment->id, "debt_id" => $this->debt->id, "person" => "Larry", "source_id" => $this->bank->id])
    ->and(array_keys($payment))->not->toContain("paid");
});

it("takes the payments out of the expenses type, and has everything by default", function () {
  expect(collect(debtSearch($this, "type=expenses"))->pluck("description")->all())->toBe(["tacos"])
    ->and(collect(debtSearch($this))->pluck("description")->all())->toContain("rx 9070 xt", "PAGO 1/6", "tacos");
});

it("finds a debt and its payments by the person", function () {
  $rows = debtSearch($this, "q=larry");

  expect(collect($rows)->pluck("type")->sort()->values()->all())->toBe(["debt", "expense"]);
  expect(debtSearch($this, "q=nobody"))->toBe([]);
});

it("filters the debts and their payments by category and by amount", function () {
  expect(collect(debtSearch($this, "category_id={$this->tech->id}"))->pluck("type")->sort()->values()->all())->toBe(["debt", "expense"]);
  expect(collect(debtSearch($this, "type=debts&min=10000"))->pluck("type")->all())->toBe(["debt"]);
  expect(collect(debtSearch($this, "type=debts&max=3000"))->pluck("type")->all())->toBe(["expense"]);
});

it("does not show the debts of other people", function () {
  Debt::factory()->of("Beto", 999, "2026-11-01")->create();

  expect(collect(debtSearch($this, "type=debts"))->where("type", "debt")->pluck("person")->all())->toBe(["Larry"]);
});

it("keeps refusing a type it does not know", function () {
  $this->getJson("/search?type=debts,nope")->assertStatus(400);
  $this->getJson("/search?type=debts")->assertOk();
});
