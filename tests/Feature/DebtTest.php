<?php

use App\Models\Category;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Source;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Passport\Passport;

/*
 * The debts (phase 3.10b): their endpoints, the conversion of an expense into a debt and the link of the expenses that pay one.
 * What they do to the money is in DebtBalanceTest.
 */

beforeEach(function () {
  config(["expenses.balance_start" => "2026-09-01"]);
  Carbon::setTestNow("2026-12-01");

  $this->user = User::factory()->create();
  $this->bank = Source::factory()->for($this->user)->create(["name" => "bank"]);
  $this->card = Source::factory()->for($this->user)->cutoff(15)->create(["name" => "card 15"]);
  $this->category = Category::factory()->for($this->user)->create(["name" => "Tech"]);
  Income::factory()->for($this->bank)->on("2026-09-01")->create(["amount" => 100000, "skip_budget" => true]);

  Passport::actingAs($this->user);
});

afterEach(fn () => Carbon::setTestNow());

describe("creating one", function () {
  it("saves the person, the amount, the date and what goes with them, and says nothing has been paid", function () {
    $response = $this->postJson("/debts", [
      "person" => "Larry", "amount" => 15571.35, "date" => "2026-11-10", "description" => "rx 9070 xt",
    ])->assertStatus(201);

    expect($response->json())->toMatchArray([
      "person" => "Larry", "amount" => 15571.35, "currency" => "MXN", "date" => "2026-11-10", "description" => "rx 9070 xt",
      "paid" => 0, "pending" => 15571.35, "payments" => [],
    ]);
    expect($response->json())->not->toHaveKey("category_id");
    expect(Debt::where("user_id", $this->user->id)->count())->toBe(1);
  });

  it("works without a description", function () {
    $this->postJson("/debts", ["person" => "Ana", "amount" => 500, "date" => "2026-11-10"])->assertStatus(201)->assertJsonPath("description", null);
  });

  it("has no category: a category in the request is not saved", function () {
    $response = $this->postJson("/debts", ["person" => "Ana", "amount" => 500, "date" => "2026-11-10", "category_id" => $this->category->id])->assertStatus(201);

    expect($response->json())->not->toHaveKey("category_id");
  });

  it("refuses what is not a debt, and saves nothing", function () {
    $ok = ["person" => "Larry", "amount" => 100, "date" => "2026-11-10"];

    $bodies = [
      [...$ok, "person" => ""], [...$ok, "person" => "   "], [...$ok, "person" => null], [...$ok, "person" => ["Larry"]], [...$ok, "person" => str_repeat("a", 256)],
      [...$ok, "amount" => 0], [...$ok, "amount" => -5], [...$ok, "amount" => "much"], [...$ok, "amount" => null],
      [...$ok, "date" => "2026-02-30"], [...$ok, "date" => "10/11/2026"], [...$ok, "date" => null],
      [...$ok, "currency" => "USD"], [...$ok, "description" => ["x"]],
    ];

    foreach ($bodies as $body) {
      $this->postJson("/debts", $body)->assertStatus(400)->assertExactJson(["error"]);
    }

    expect(Debt::whereHas("contact", fn($q) => $q->where("name", "Larry"))->count())->toBe(0);
  });
});

describe("listing them", function () {
  it("gives the newest first with what is paid, what is left and the payments of each, and none of other people", function () {
    $old = Debt::factory()->for($this->user)->of("Ana", 1000, "2026-09-15")->create();
    $new = Debt::factory()->for($this->user)->of("Larry", 15571.35, "2026-11-10")->create();
    Debt::factory()->of("Beto", 999, "2026-11-01")->create();
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "description" => "PAGO larry 1/6", "debt_id" => $new->id]);
    Expense::factory()->for($this->bank)->on("2026-10-01")->create(["amount" => 400, "debt_id" => $old->id]);

    $debts = debtList($this->user);

    expect(array_column($debts, "person"))->toBe(["Larry", "Ana"]);
    expect([$debts[0]["paid"], $debts[0]["pending"], $debts[1]["paid"], $debts[1]["pending"]])->toBe([2495.23, 13076.12, 400, 600]);
    expect($debts[0]["payments"])->toHaveCount(1)
      ->and($debts[0]["payments"][0])->toMatchArray(["amount" => 2495.23, "date" => "2026-11-27", "description" => "PAGO larry 1/6", "source_id" => $this->bank->id]);
    expect(array_keys($debts[0]))->not->toContain("user_id")->not->toContain("created_at");
  });

  it("is empty when there are none", function () {
    expect(debtList($this->user))->toBe([]);
  });

  it("counts a debt of a month to come as it is, with nothing paid", function () {
    Debt::factory()->for($this->user)->of("Ana", 800, "2027-03-10")->create();

    expect(debtList($this->user)[0]["pending"])->toBe(800);
  });
});

describe("editing one", function () {
  it("changes what it is sent and keeps the rest", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create(["description" => "gpu"]);

    $this->putJson("/debts/{$debt->id}", ["amount" => 1200, "person" => "Larry G"])->assertOk()
      ->assertJsonPath("amount", 1200)->assertJsonPath("person", "Larry G")->assertJsonPath("description", "gpu")->assertJsonPath("date", "2026-11-10");
  });

  it("recalculates what is left with the new amount", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();
    Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 300, "debt_id" => $debt->id]);

    $this->putJson("/debts/{$debt->id}", ["amount" => 2000])->assertOk()->assertJsonPath("pending", 1700);
  });

  it("refuses what is not valid, and the debt of someone else", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();
    $theirs = Debt::factory()->of("Beto", 500, "2026-11-10")->create();

    $this->putJson("/debts/{$debt->id}", ["amount" => 0])->assertStatus(400);
    $this->putJson("/debts/{$debt->id}", ["person" => ""])->assertStatus(400);
    $this->putJson("/debts/{$debt->id}", ["date" => "nope"])->assertStatus(400);
    $this->putJson("/debts/{$theirs->id}", ["amount" => 1])->assertStatus(400);
    $this->putJson("/debts/999999", ["amount" => 1])->assertStatus(400);

    expect([$debt->fresh()->amount, $theirs->fresh()->amount])->toBe([1000.0, 500.0]);
  });

});

describe("deleting one", function () {
  it("keeps one with payments until they are unlinked or deleted", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();
    $payment = Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 300, "debt_id" => $debt->id]);

    $this->deleteJson("/debts/{$debt->id}")->assertStatus(400);
    $this->putJson("/expenses/{$payment->id}", ["debt_id" => null])->assertOk();
    $this->deleteJson("/debts/{$debt->id}")->assertOk();

    expect(Debt::find($debt->id))->toBeNull();
    expect([$payment->fresh()->debt_id, $payment->fresh()->amount])->toBe([null, 300.0]);
  });

  it("does not delete the debt of someone else or one that is not there", function () {
    $theirs = Debt::factory()->of("Beto", 500, "2026-11-10")->create();

    $this->deleteJson("/debts/{$theirs->id}")->assertStatus(400);
    $this->deleteJson("/debts/999999")->assertStatus(400);

    expect(Debt::find($theirs->id))->not->toBeNull();
  });
});

describe("converting an expense into a debt", function () {
  /** The graphics card of the user: 15,571.35 on the bank, 10 November 2026, and the first of its payments. */
  function gpuExpense($test): array {
    $gpu = Expense::factory()->for($test->bank)->on("2026-11-10")->create(["amount" => 15571.35, "description" => "rx 9070 xt", "category_id" => $test->category->id]);
    $payment = Expense::factory()->for($test->bank)->on("2026-11-27")->create(["amount" => 2495.23, "description" => "PAGO larry 1/6", "category_id" => $test->category->id]);

    return [$gpu, $payment];
  }

  it("makes the debt with what the expense had and deletes the expense", function () {
    [$gpu] = gpuExpense($this);

    $response = $this->postJson("/debts", ["from_expense_id" => $gpu->id, "person" => "Larry"])->assertStatus(201);

    expect($response->json())->toMatchArray([
      "person" => "Larry", "amount" => 15571.35, "date" => "2026-11-10", "description" => "rx 9070 xt",
      "pending" => 15571.35, "expense_period" => "2026-11",
    ]);
    expect(Expense::find($gpu->id))->toBeNull();
  });

  it("takes the money of the month off spending, and then the payment linked to it goes on counting", function () {
    [$gpu, $payment] = gpuExpense($this);
    $before = $this->getJson("/data?date=2026-11-01")->json("summary");

    $debt = $this->postJson("/debts", ["from_expense_id" => $gpu->id, "person" => "Larry"])->json("id");
    $this->putJson("/expenses/{$payment->id}", ["debt_id" => $debt])->assertOk();

    $after = $this->getJson("/data?date=2026-11-01")->json("summary");
    $debts = debtList($this->user);

    expect($after["spent"])->toBe(round($before["spent"] - 15571.35, 2))
      ->and($after["pending_debts"])->toBe(13076.12)
      ->and($debts[0]["pending"])->toBe(13076.12)
      ->and($debts[0]["payments"][0]["id"])->toBe($payment->id);
    // Before, the purchase and its payment both weighed on the balance; now it is the debt and the payment, once.
    expect($after["total_money"])->toBe(round($before["total_money"] + 2495.23, 2));
  });

  it("lets the request change what comes from the expense", function () {
    [$gpu] = gpuExpense($this);

    $this->postJson("/debts", ["from_expense_id" => $gpu->id, "person" => "Larry", "amount" => 14971.35, "description" => "GPU", "date" => "2026-11-12"])
      ->assertStatus(201)->assertJsonPath("amount", 14971.35)->assertJsonPath("description", "GPU")->assertJsonPath("date", "2026-11-12");
  });

  it("says the billing month of the expense by the cutoff of its source", function () {
    $expense = Expense::factory()->for($this->card)->on("2026-11-10")->create(["amount" => 900]);

    $this->postJson("/debts", ["from_expense_id" => $expense->id, "person" => "Ana"])->assertStatus(201)->assertJsonPath("expense_period", "2026-10");
  });

  it("refuses an expense that is not the user's, a refund, an instalment, a recurring one or one that already pays a debt, and keeps it", function () {
    $theirs = Expense::factory()->for(Source::factory()->for(User::factory()->create())->create())->create(["amount" => 100]);
    $refund = Expense::factory()->for($this->bank)->on("2026-11-10")->create(["amount" => -50]);
    $instalments = Expense::factory()->for($this->card)->instalments(3)->on("2026-11-10")->create(["amount" => 900]);
    $recurring = Expense::factory()->for($this->bank)->recurring()->on("2026-11-10")->create(["amount" => 99]);
    $linked = Expense::factory()->for($this->bank)->on("2026-11-10")->create(["amount" => 70, "debt_id" => Debt::factory()->for($this->user)->create()->id]);

    foreach ([$theirs, $refund, $instalments, $recurring, $linked] as $expense) {
      $this->postJson("/debts", ["from_expense_id" => $expense->id, "person" => "Larry"])->assertStatus(400);
      expect(Expense::find($expense->id))->not->toBeNull();
    }

    $this->postJson("/debts", ["from_expense_id" => 999999, "person" => "Larry"])->assertStatus(400);
    expect(Debt::whereHas("contact", fn($q) => $q->where("name", "Larry"))->count())->toBe(0);
  });

  it("does nothing when the debt is not valid: the expense stays", function () {
    [$gpu] = gpuExpense($this);

    $this->postJson("/debts", ["from_expense_id" => $gpu->id])->assertStatus(400);
    $this->postJson("/debts", ["from_expense_id" => $gpu->id, "person" => "Larry", "amount" => 0])->assertStatus(400);

    expect(Expense::find($gpu->id))->not->toBeNull();
    expect(Debt::whereHas("contact", fn($q) => $q->where("name", "Larry"))->count())->toBe(0);
  });

  it("leaves nothing behind when the expense cannot be deleted: the debt is not made either", function () {
    [$gpu] = gpuExpense($this);
    Expense::deleting(fn() => throw new Exception("the expense could not be deleted"));

    try {
      $this->postJson("/debts", ["from_expense_id" => $gpu->id, "person" => "Larry"])->assertStatus(400)->assertExactJson(["error"]);
    } finally {
      Expense::flushEventListeners();
    }

    expect(Debt::whereHas("contact", fn($q) => $q->where("name", "Larry"))->count())->toBe(0);
    expect(Expense::find($gpu->id))->not->toBeNull();
  });

  it("needs the amount in pesos when the expense is of a source in another currency", function () {
    $dollars = Source::factory()->for($this->user)->create(["name" => "dollars", "currency" => "USD"]);
    $expense = Expense::factory()->for($dollars)->on("2026-11-10")->create(["amount" => 50]);

    $this->postJson("/debts", ["from_expense_id" => $expense->id, "person" => "Larry"])->assertStatus(400);
    expect(Expense::find($expense->id))->not->toBeNull();

    $this->postJson("/debts", ["from_expense_id" => $expense->id, "person" => "Larry", "amount" => 1000])->assertStatus(201)->assertJsonPath("amount", 1000);
    expect(Expense::find($expense->id))->toBeNull();
  });
});

describe("the expenses that pay a debt", function () {
  it("can be created and edited linked to a debt of the user, and unlinked with null", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();

    $id = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-11-20", "amount" => 300, "debt_id" => $debt->id])->assertStatus(201)->json("id");
    expect(Expense::find($id)->debt_id)->toBe($debt->id);

    $other = Expense::factory()->for($this->bank)->on("2026-11-21")->create(["amount" => 100]);
    $this->putJson("/expenses/{$other->id}", ["debt_id" => $debt->id])->assertOk();
    expect($other->fresh()->debt_id)->toBe($debt->id);
    expect(debtList($this->user)[0]["pending"])->toBe(600);

    $this->putJson("/expenses/{$other->id}", ["debt_id" => null])->assertOk();
    expect($other->fresh()->debt_id)->toBeNull();
    expect(debtList($this->user)[0]["pending"])->toBe(700);
  });

  it("comes in /data with its debt_id", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();
    Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 300, "debt_id" => $debt->id]);

    $items = collect($this->getJson("/data?date=2026-11-01")->json("sources"))->firstWhere("id", $this->bank->id)["expenses"];

    expect($items[0]["debt_id"])->toBe($debt->id);
  });

  it("cannot pay the debt of someone else or one that is not there", function () {
    $theirs = Debt::factory()->of("Beto", 500, "2026-11-10")->create();
    $expense = Expense::factory()->for($this->bank)->on("2026-11-21")->create(["amount" => 100]);

    foreach ([$theirs->id, 999999, "abc", 1.5] as $id) {
      $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-11-20", "amount" => 300, "debt_id" => $id])->assertStatus(400);
      $this->putJson("/expenses/{$expense->id}", ["debt_id" => $id])->assertStatus(400);
    }

    expect($expense->fresh()->debt_id)->toBeNull();
  });

  it("has to be a plain expense: not an instalment, not a recurring one, and it cannot become one while it pays", function () {
    $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();
    $plain = Expense::factory()->for($this->bank)->on("2026-11-21")->create(["amount" => 100, "debt_id" => $debt->id]);
    $instalments = Expense::factory()->for($this->card)->instalments(3)->on("2026-11-21")->create(["amount" => 900]);

    $this->postJson("/expenses", ["source_id" => $this->card->id, "date" => "2026-11-20", "amount" => 300, "instalments" => 3, "debt_id" => $debt->id])->assertStatus(400);
    $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-11-20", "amount" => 300, "recurs_every" => 1, "debt_id" => $debt->id])->assertStatus(400);
    $this->putJson("/expenses/{$instalments->id}", ["debt_id" => $debt->id])->assertStatus(400);
    $this->putJson("/expenses/{$plain->id}", ["instalments" => 3])->assertStatus(400);
    $this->putJson("/expenses/{$plain->id}", ["recurs_every" => 1])->assertStatus(400);

    expect([$plain->fresh()->instalments, $plain->fresh()->recurs_every, $instalments->fresh()->debt_id])->toBe([null, null, null]);
  });
});

it("counts in the list of debts a payment that is billed later, which the months before do not count yet", function () {
  $debt = Debt::factory()->for($this->user)->of("Larry", 1000, "2026-11-10")->create();

  $this->postJson("/expenses", [
    "source_id" => $this->card->id, "date" => "2026-12-20", "next" => true, "amount" => 400,
    "category_id" => $this->category->id, "debt_id" => $debt->id,
  ])->assertStatus(201);

  expect(debtList($this->user)[0])->toMatchArray(["paid" => 400, "pending" => 600]);
  expect($this->getJson("/data?date=2026-12-01")->json("debts.0"))->toMatchArray(["paid" => 0, "pending" => 1000]);
  expect($this->getJson("/data?date=2027-01-01")->json("debts.0"))->toMatchArray(["paid" => 400, "pending" => 600]);
});

it("takes no new payment once a debt is paid, and its payments can still be edited", function () {
  $debt = Debt::factory()->for($this->user)->of("Larry", 300, "2026-11-10")->create();
  $payment = ["source_id" => $this->bank->id, "date" => "2026-11-20", "amount" => 300, "debt_id" => $debt->id];
  $paid = $this->postJson("/expenses", $payment)->assertStatus(201)->json("id");
  $plain = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-11-21", "amount" => 50])->json("id");

  $this->postJson("/expenses", ["amount" => 1] + $payment)->assertStatus(400);
  $this->putJson("/expenses/$plain", ["debt_id" => $debt->id])->assertStatus(400);
  $this->putJson("/expenses/$paid", ["amount" => 300, "debt_id" => $debt->id])->assertOk();
});
