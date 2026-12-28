<?php

use App\Models\Category;
use App\Models\Debt;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Setting;
use App\Models\Source;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Passport\Passport;

/*
 * A debt (phase 3.10b) is what the user owes to a person for something that person paid for them. It is not an expense and touches
 * no account: it is paid with ordinary expenses linked to it, which are what count as spending when they are paid, and what is left is
 * subtracted from the running balance (`total_money`) from the month the debt was made.
 */

/** The summary of a month of the user acting. */
function debtSummary($test, string $month): array {
  return $test->getJson("/data?date=$month-01")->assertOk()->json("summary");
}

/** A debt of the user for 15,571.35 made on 10 November 2026: a graphics card that Larry paid. */
function gpuDebt(User $user, array $attributes = []): Debt {
  return Debt::factory()->for($user)->of("Larry", 15571.35, "2026-11-10")->create($attributes);
}

beforeEach(function () {
  config(["expenses.balance_start" => "2026-09-01"]);
  Carbon::setTestNow("2026-12-01");

  $this->user = User::factory()->create();
  $this->bank = Source::factory()->for($this->user)->create(["name" => "bank"]);
  $this->card = Source::factory()->for($this->user)->cutoff(15)->create(["name" => "card 15"]);
  $this->dollars = Source::factory()->for($this->user)->create(["name" => "dollars", "currency" => "USD"]);
  ExchangeRate::create(["user_id" => $this->user->id, "currency" => "USD", "rate" => 20]);

  Income::factory()->for($this->bank)->on("2026-09-01")->create(["amount" => 100000, "skip_budget" => true]);

  Passport::actingAs($this->user);
});

afterEach(fn () => Carbon::setTestNow());

describe("what is left of a debt", function () {
  it("is the whole amount from the month of the debt, and nothing before it", function () {
    gpuDebt($this->user);

    expect(debtSummary($this, "2026-10")["pending_debts"])->toBe(0)
      ->and(debtSummary($this, "2026-11")["pending_debts"])->toBe(15571.35)
      ->and(debtSummary($this, "2026-12")["pending_debts"])->toBe(15571.35);
  });

  it("goes down with each payment from the month it is billed in", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->on("2026-12-20")->create(["amount" => 2595.23, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-10")["pending_debts"])->toBe(0)
      ->and(debtSummary($this, "2026-11")["pending_debts"])->toBe(13076.12)
      ->and(debtSummary($this, "2026-12")["pending_debts"])->toBe(10480.89);
  });

  it("counts a payment by the period of its source: a card with cutoff 15 bills the 10th of December in November", function () {
    $debt = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->card)->on("2026-12-10")->create(["amount" => 400, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-11")["pending_debts"])->toBe(600)
      ->and(debtSummary($this, "2026-12")["pending_debts"])->toBe(600);
  });

  it("counts a payment billed next period one month later", function () {
    $debt = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->bank)->next()->on("2026-11-20")->create(["amount" => 400, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-11")["pending_debts"])->toBe(1000)
      ->and(debtSummary($this, "2026-12")["pending_debts"])->toBe(600);
  });

  it("converts a payment of a source in dollars with its rate", function () {
    $debt = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->dollars)->on("2026-11-20")->create(["amount" => 10, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-11")["pending_debts"])->toBe(800);
  });

  it("never goes below zero when a debt is paid more than it is", function () {
    $debt = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 1200, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-11")["pending_debts"])->toBe(0);
  });

  it("adds up the debts and leaves out the ones of other people and the payments that are not linked", function () {
    $mine = gpuDebt($this->user, ["amount" => 1000]);
    gpuDebt($this->user, ["amount" => 500, "person" => "Ana"]);
    Debt::factory()->of("Beto", 9999, "2026-11-01")->create(); // someone else's
    Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 300, "debt_id" => $mine->id]);
    Expense::factory()->for($this->bank)->on("2026-11-21")->create(["amount" => 700]); // not a payment

    expect(debtSummary($this, "2026-11")["pending_debts"])->toBe(1200);
  });

  it("is null before the balance start, like the rest of the balance", function () {
    gpuDebt($this->user, ["date" => "2026-07-01"]);

    expect(debtSummary($this, "2026-08")["pending_debts"])->toBeNull();
  });

  it("is in every month of /history, the ones to come included", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->recurring()->on("2026-11-05")->create(["amount" => 50]); // the months to come only show up with one that goes on

    $months = collect($this->getJson("/history")->assertOk()->json("months"))->keyBy("month");

    expect($months["2026-10-01"]["pending_debts"])->toBe(0)
      ->and($months["2026-11-01"]["pending_debts"])->toBe(13076.12)
      ->and($months["2027-02-01"]["pending_debts"])->toBe(13076.12); // no calendar of payments: it waits for the next one
  });
});

describe("what the debts are paid with in the month", function () {
  it("is what the expenses that pay debts bill in the month, already inside spent", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->on("2026-12-20")->create(["amount" => 2595.23, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->on("2026-11-28")->create(["amount" => 100]); // not a payment

    $november = debtSummary($this, "2026-11");

    expect($november["debt_payments"])->toBe(2495.23)
      ->and($november["spent"])->toBe(2595.23)
      ->and(debtSummary($this, "2026-12")["debt_payments"])->toBe(2595.23)
      ->and(debtSummary($this, "2026-10")["debt_payments"])->toBe(0);
  });

  it("goes by the period of the source of the payment and converts a source in dollars", function () {
    $debt = gpuDebt($this->user, ["amount" => 5000]);
    Expense::factory()->for($this->card)->on("2026-12-10")->create(["amount" => 400, "debt_id" => $debt->id]); // cutoff 15: November's period
    Expense::factory()->for($this->dollars)->on("2026-11-20")->create(["amount" => 10, "debt_id" => $debt->id]);

    expect(debtSummary($this, "2026-11")["debt_payments"])->toBe(600)
      ->and(debtSummary($this, "2026-12")["debt_payments"])->toBe(0);
  });

  it("is in every month of /history", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);

    $months = collect($this->getJson("/history")->assertOk()->json("months"))->keyBy("month");

    expect($months["2026-11-01"]["debt_payments"])->toBe(2495.23)->and($months["2026-12-01"]["debt_payments"])->toBe(0);
  });
});

describe("the debts of the month in /data", function () {
  it("has the debts made in the month and the older ones that still have something left, newest first, with what is paid and left as of that month", function () {
    $gpu = gpuDebt($this->user);
    $ana = Debt::factory()->for($this->user)->of("Ana", 800, "2026-11-25")->create(["description" => "dinner"]);
    Debt::factory()->for($this->user)->of("Beto", 300, "2026-10-30")->create();
    Debt::factory()->of("Other", 999, "2026-11-12")->create(); // someone else's
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $gpu->id]);
    Expense::factory()->for($this->bank)->on("2026-12-20")->create(["amount" => 2595.23, "debt_id" => $gpu->id]);

    $november = $this->getJson("/data?date=2026-11-01")->assertOk()->json("debts");

    expect(array_column($november, "person"))->toBe(["Ana", "Larry", "Beto"])
      ->and($november[1])->toMatchArray(["id" => $gpu->id, "amount" => 15571.35, "date" => "2026-11-10", "paid" => 2495.23, "pending" => 13076.12])
      ->and($november[0])->toMatchArray(["id" => $ana->id, "description" => "dinner", "paid" => 0, "pending" => 800]);
    expect(array_keys($november[0]))->not->toContain("user_id")->not->toContain("created_at");
  });

  it("shows the state of the debt of that month, not of today", function () {
    $gpu = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-12-20")->create(["amount" => 2595.23, "debt_id" => $gpu->id]);

    expect($this->getJson("/data?date=2026-11-01")->json("debts.0.pending"))->toBe(15571.35)
      ->and($this->getJson("/data?date=2026-12-01")->json("debts.0.pending"))->toBe(12976.12);
  });

  it("is not there before the month of its date, is there from then on while something is left, and goes after the month where it is paid off", function () {
    $debt = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->bank)->on("2026-12-10")->create(["amount" => 400, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->on("2027-01-10")->create(["amount" => 600, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->recurring()->on("2026-11-05")->create(["amount" => 50]); // so there are months to come

    $debts = fn(string $month) => $this->getJson("/data?date=$month-01")->json("debts");

    expect($debts("2026-10"))->toBe([])
      ->and($debts("2026-11"))->toHaveCount(1)
      ->and($debts("2026-12"))->toHaveCount(1)
      ->and($debts("2026-12")[0]["pending"])->toBe(600)
      // The month of the payment that settles it still has it, so the form of that payment finds its debt.
      ->and($debts("2027-01")[0]["pending"])->toBe(0)
      ->and($debts("2027-02"))->toBe([]);
  });

  it("also says what is left counting every payment, and lists them", function () {
    $gpu = gpuDebt($this->user, ["amount" => 1000]);
    Expense::factory()->for($this->bank)->on("2026-12-10")->create(["amount" => 400, "debt_id" => $gpu->id]);

    $november = $this->getJson("/data?date=2026-11-01")->json("debts.0");

    expect($november)->toMatchArray(["paid" => 0, "pending" => 1000, "total_paid" => 400, "total_pending" => 600])
      ->and(array_column($november["payments"], "amount"))->toBe([400]);
  });

  it("keeps a debt that was paid off in the month it was made, and shows it in the months to come when nothing is paid", function () {
    $paid = gpuDebt($this->user, ["amount" => 500]);
    Expense::factory()->for($this->bank)->on("2026-11-20")->create(["amount" => 500, "debt_id" => $paid->id]);
    gpuDebt($this->user, ["amount" => 300, "person" => "Ana"]);
    Expense::factory()->for($this->bank)->recurring()->on("2026-11-05")->create(["amount" => 50]);

    expect(array_column($this->getJson("/data?date=2026-11-01")->json("debts"), "person"))->toBe(["Ana", "Larry"]); // the same date: the newest first
    expect(array_column($this->getJson("/data?date=2027-02-01")->json("debts"), "person"))->toBe(["Ana"]);
  });
});

describe("the balance", function () {
  it("subtracts what is left of the debts", function () {
    $before = debtSummary($this, "2026-11");
    gpuDebt($this->user);
    $after = debtSummary($this, "2026-11");

    expect($after["total_money"])->toBe(round($before["total_money"] - 15571.35, 2))
      ->and($after["cash"])->toBe($before["cash"]);
  });

  it("drops once, when the debt is made, and stays flat while it is paid", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);
    Expense::factory()->for($this->bank)->on("2026-12-20")->create(["amount" => 2595.23, "debt_id" => $debt->id]);

    $october = debtSummary($this, "2026-10")["total_money"];

    expect(debtSummary($this, "2026-11")["total_money"])->toBe(round($october - 15571.35, 2))
      ->and(debtSummary($this, "2026-12")["total_money"])->toBe(round($october - 15571.35, 2));
  });

  it("is cash minus debt minus instalments minus debts, in every month", function () {
    $debt = gpuDebt($this->user);
    Expense::factory()->for($this->card)->on("2026-11-20")->instalments(3)->create(["amount" => 900]);
    Expense::factory()->for($this->bank)->on("2026-11-27")->create(["amount" => 2495.23, "debt_id" => $debt->id]);

    foreach (["2026-09", "2026-10", "2026-11", "2026-12", "2027-01"] as $month) {
      $s = debtSummary($this, $month);

      expect($s["total_money"])->toEqualWithDelta($s["cash"] - $s["debt"] - $s["pending_instalments"] - $s["pending_debts"], 0.005, $month);
    }
  });
});

describe("what a debt does not touch", function () {
  /** A user with the same sources, settings and expenses; the payments are linked to a debt or not. */
  function debtWorld(bool $withDebt): User {
    $user = User::factory()->create();
    Setting::create(["user_id" => $user->id, "balance_start" => "2026-09-01", "budget_start" => "2026-09-01", "monthly_budget" => 20000]);
    ExchangeRate::create(["user_id" => $user->id, "currency" => "USD", "rate" => 20]);

    $bank = Source::factory()->for($user)->create(["name" => "bank"]);
    $card = Source::factory()->for($user)->cutoff(15)->create(["name" => "card"]);
    $dollars = Source::factory()->for($user)->create(["name" => "dollars", "currency" => "USD"]);
    $category = Category::factory()->for($user)->create(["name" => "Tech"]);
    $debt = $withDebt ? gpuDebt($user) : null;

    Income::factory()->for($bank)->on("2026-09-01")->create(["amount" => 100000, "skip_budget" => true]);
    Expense::factory()->for($bank)->on("2026-09-05")->create(["amount" => 400, "category_id" => $category->id]);
    Expense::factory()->for($card)->on("2026-10-20")->instalments(3)->create(["amount" => 900]);

    foreach ([[$bank, "2026-11-27", 2495.23], [$card, "2026-12-10", 2595.23], [$bank, "2027-01-05", 2595.23], [$dollars, "2027-02-10", 130]] as [$source, $date, $amount]) {
      Expense::factory()->for($source)->on($date)->create(["amount" => $amount, "category_id" => $category->id, "debt_id" => $debt?->id]);
    }

    return $user;
  }

  /** The money of a month as /data says it, without what is the debt's own (what it subtracts and the part of `spent` that pays it). */
  function debtMoney($test, User $user, string $month): array {
    Passport::actingAs($user);
    $data = $test->getJson("/data?date=$month-01")->assertOk()->json();

    return [
      "summary" => collect($data["summary"])->except(["total_money", "pending_debts", "debt_payments"])->all(),
      "sources" => collect($data["sources"])->mapWithKeys(fn($s) => [$s["name"] => [$s["balance"], $s["previous_balance"]]])->all(),
      "categories" => collect($data["categories"])->mapWithKeys(fn($c) => [$c["name"] => [$c["expenses_count"], $c["expenses_sum_amount"]]])->all(),
    ];
  }

  it("gives the same spending, positions, budget and categories as the same payments written as plain expenses", function () {
    $with = debtWorld(true);
    $without = debtWorld(false);

    for ($month = Carbon::parse("2026-09-01"); $month->lte("2027-04-01"); $month->addMonth()) {
      $key = $month->format("Y-m");

      expect(debtMoney($this, $with, $key))->toEqual(debtMoney($this, $without, $key), "the month $key");
    }
  });

  it("gives the same months in /history, except what the debt itself subtracts", function () {
    $with = debtWorld(true);
    $without = debtWorld(false);

    Passport::actingAs($with);
    $mine = collect($this->getJson("/history")->assertOk()->json("months"))->keyBy("month");
    Passport::actingAs($without);
    $theirs = collect($this->getJson("/history")->assertOk()->json("months"))->keyBy("month");

    foreach ($mine as $month => $row) {
      expect(collect($row)->except(["total_money", "pending_debts", "debt_payments"])->all())
        ->toEqual(collect($theirs[$month])->except(["total_money", "pending_debts", "debt_payments"])->all(), "the month $month");

      // The only difference in the balance is what is left of the debt.
      if ($row["total_money"] !== null) {
        expect($row["total_money"])->toEqualWithDelta($theirs[$month]["total_money"] - $row["pending_debts"], 0.005, $month);
      }
    }
  });
});
