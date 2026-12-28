<?php

use App\Models\Expense;
use App\Models\Collection;
use App\Models\Income;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Passport\Passport;

beforeEach(function () {
  Carbon::setTestNow("2026-11-20");
  $this->user = User::factory()->create();
  Passport::actingAs($this->user);
  Setting::create(["user_id" => $this->user->id, "balance_start" => "2026-10-01", "budget_start" => "2026-10-01", "monthly_budget" => 5000]);
  $this->bank = $this->user->sources()->create(["name" => "bank"]);
  $this->card = $this->user->sources()->create(["name" => "card", "cutoff" => 0]);
  $this->category = $this->user->categories()->create(["name" => "A"]);
  $this->bank->incomes()->create(["date" => "2026-10-01", "amount" => 10000, "skip_budget" => true]);

  $this->lend = fn(array $more = []) => $this->postJson("/lent", ["person" => "Ana", "amount" => 1000, "date" => "2026-10-05", "source_id" => $this->bank->id, ...$more]);
  $this->collect = fn(array $more = []) => $this->postJson("/collections", ["person" => "Ana", "amount" => 400, "date" => "2026-11-05", "source_id" => $this->bank->id, ...$more]);
  $this->month = function (string $month) {
    $data = $this->getJson("/data?date=$month-01")->assertOk()->json();
    $bank = collect($data["sources"])->firstWhere("name", "bank");

    return [
      "debit" => $data["summary"]["cash"], "balance" => $data["summary"]["total_money"], "spent" => $data["summary"]["spent"],
      "owed" => $data["summary"]["pending_lent"], "bank" => $bank["balance"],
    ];
  };
});

afterEach(fn() => Carbon::setTestNow());

it("takes a loan out of the account and counts it as spent, without adding what is owed to the balance", function () {
  ($this->lend)(["category_id" => $this->category->id])->assertStatus(201);

  expect(($this->month)("2026-10"))->toBe(["debit" => 9000, "balance" => 9000, "spent" => 1000, "owed" => 1000, "bank" => 9000]);
  expect($this->getJson("/data?date=2026-10-01")->json("categories.0.expenses_sum_amount"))->toBe(1000);
  expect($this->getJson("/data?date=2026-10-01")->json("sources.0.loans.0.person"))->toBe("Ana");
});

it("only writes down what was already lent", function () {
  ($this->lend)(["source_id" => null])->assertStatus(201);
  ($this->lend)(["source_id" => null, "category_id" => $this->category->id])->assertStatus(400);

  expect(($this->month)("2026-10"))->toBe(["debit" => 10000, "balance" => 10000, "spent" => 0, "owed" => 1000, "bank" => 10000]);
});

it("gives back in the month of the collection what had counted, also in the category", function () {
  ($this->lend)(["category_id" => $this->category->id]);
  ($this->collect)()->assertStatus(201)->assertJsonPath("amount", 400)->assertJsonPath("excess", 0);

  expect(($this->month)("2026-10"))->toBe(["debit" => 9000, "balance" => 9000, "spent" => 1000, "owed" => 1000, "bank" => 9000]);
  expect(($this->month)("2026-11"))->toBe(["debit" => 9400, "balance" => 9400, "spent" => -400, "owed" => 600, "bank" => 9400]);
  expect($this->getJson("/data?date=2026-11-01")->json("categories.0.expenses_sum_amount"))->toBe(-400);
  expect($this->getJson("/data?date=2026-11-01")->json("summary.budget_left"))->toBe(5000 - 1000 + 5000 + 400);
  expect($this->getJson("/data?date=2026-11-01")->json("lent.0"))->toMatchArray(["pending" => 600, "total_paid" => 400]);
});

it("discounts the part of others when they pay, in the category of the expense", function () {
  $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900, "category_id" => $this->category->id,
    "shares" => [["person" => "Ana", "amount" => 600]]])->assertStatus(201);
  ($this->collect)(["amount" => 600])->assertStatus(201);

  expect(($this->month)("2026-10")["spent"])->toBe(900);
  expect(($this->month)("2026-11"))->toMatchArray(["spent" => -600, "owed" => 0, "bank" => 9700]);
  expect($this->getJson("/data?date=2026-11-01")->json("categories.0.expenses_sum_amount"))->toBe(-600);
});

it("pays the oldest first, and saves what is over as an income", function () {
  $new = ($this->lend)(["amount" => 200, "date" => "2026-10-20"])->json("id");
  $old = ($this->lend)(["amount" => 100, "date" => "2026-10-02"])->json("id");

  $response = ($this->collect)(["amount" => 350])->assertStatus(201);

  expect($response->json("items"))->toBe([["debt_id" => $old, "amount" => 100], ["debt_id" => $new, "amount" => 200]])
    ->and($response->json("excess"))->toBe(50)
    ->and(Income::where("description", "PAGO Ana")->sole()->amount)->toBe(50.0);
  expect(($this->month)("2026-11")["bank"])->toBe(10050);

  ($this->collect)()->assertStatus(400);
});

it("applies a collection to the record it names, and applies it anew when it changes", function () {
  ($this->lend)(["amount" => 100, "date" => "2026-10-02"]);
  $new = ($this->lend)(["amount" => 200, "date" => "2026-10-20"])->json("id");

  $id = ($this->collect)(["debt_id" => $new, "amount" => 250])->assertStatus(201)->assertJsonPath("excess", 50)->json("id");
  $this->putJson("/collections/{$id}", ["amount" => 150])->assertOk()->assertJsonPath("excess", 0)->assertJsonPath("items.0.amount", 150);
  expect(Income::where("description", "PAGO Ana")->count())->toBe(0);

  $this->deleteJson("/collections/{$id}")->assertOk();
  expect(Collection::count())->toBe(0)->and(($this->month)("2026-11")["owed"])->toBe(300);
});

it("keeps what has been collected covered", function () {
  $loan = ($this->lend)()->json("id");
  $expense = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900,
    "shares" => [["person" => "Beto", "amount" => 600]]])->json("id");
  ($this->collect)();
  ($this->collect)(["person" => "Beto", "amount" => 300]);

  $this->deleteJson("/lent/{$loan}")->assertStatus(400);
  $this->putJson("/lent/{$loan}", ["amount" => 399])->assertStatus(400);
  $this->deleteJson("/expenses/{$expense}")->assertStatus(400);
  $this->putJson("/expenses/{$expense}", ["shares" => []])->assertStatus(400);
  $this->putJson("/expenses/{$expense}", ["shares" => [["person" => "Beto", "amount" => 299]]])->assertStatus(400);
  $this->putJson("/expenses/{$expense}", ["shares" => [["person" => "Beto", "amount" => 300]]])->assertOk();
});

it("counts a collection into a card as a payment to it", function () {
  ($this->lend)(["source_id" => $this->card->id, "amount" => 500]);
  ($this->collect)(["source_id" => $this->card->id, "amount" => 500]);

  $data = $this->getJson("/data?date=2026-11-01")->json();

  expect($data["summary"]["debt"])->toBe(0)->and($data["summary"]["last_month_owed"])->toBe(0)->and($data["summary"]["last_month_paid"])->toBe(500);
});

it("refuses what is not the user's, and collections of nobody", function () {
  $other = User::factory()->create();
  $theirs = $other->sources()->create(["name" => "theirs"]);
  $dollars = $this->user->sources()->create(["name" => "dollars", "currency" => "USD"]);

  ($this->lend)(["source_id" => $theirs->id])->assertStatus(400);
  ($this->lend)(["source_id" => $dollars->id])->assertStatus(400);
  ($this->lend)(["amount" => 0])->assertStatus(400);
  ($this->collect)(["person" => "Nobody"])->assertStatus(400);

  $loan = ($this->lend)()->json("id");
  ($this->collect)(["source_id" => $theirs->id])->assertStatus(400);
  Passport::actingAs($other);
  $this->deleteJson("/lent/{$loan}")->assertStatus(400);
});

it("merges people with their collections, and keeps a person with history", function () {
  ($this->lend)();
  ($this->lend)(["person" => "Anna"]);
  ($this->collect)();
  [$ana, $anna] = $this->user->people()->orderBy("id")->pluck("id")->all();

  $this->deleteJson("/people/{$ana}")->assertStatus(400);
  $this->postJson("/people/{$ana}/merge", ["into" => $anna])->assertOk();

  expect(Collection::sole()->person_id)->toBe($anna)->and(($this->month)("2026-11")["owed"])->toBe(1600);
});

it("forgives what is left from its date on, without moving money", function () {
  $loan = ($this->lend)(["category_id" => $this->category->id])->json("id");
  ($this->collect)();
  $before = [($this->month)("2026-10"), ($this->month)("2026-11")];

  $this->postJson("/lent/{$loan}/forgive", ["date" => "2026-11-10"])->assertOk()->assertJsonPath("forgiven", 600);

  expect(($this->month)("2026-10"))->toBe($before[0]);
  expect(($this->month)("2026-11"))->toBe([...$before[1], "owed" => 0]);
  expect($this->getJson("/data?date=2026-11-01")->json("lent.0"))->toMatchArray(["pending" => 0, "forgiven" => 600, "total_pending" => 0]);
  expect($this->getJson("/data?date=2026-12-01")->json("lent"))->toBe([]);

  ($this->collect)()->assertStatus(400);
  $this->postJson("/lent/{$loan}/forgive")->assertStatus(400);

  $this->deleteJson("/lent/{$loan}/forgive")->assertOk();
  expect(($this->month)("2026-11")["owed"])->toBe(600);
  $this->deleteJson("/lent/{$loan}/forgive")->assertStatus(400);
});

it("forgives the part of an expense, and only what is the user's", function () {
  $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900, "shares" => [["person" => "Ana", "amount" => 600]]]);
  $share = $this->user->lent()->sole()->id;

  Passport::actingAs(User::factory()->create());
  $this->postJson("/lent/{$share}/forgive")->assertStatus(400);

  Passport::actingAs($this->user);
  $this->postJson("/lent/{$share}/forgive")->assertOk()->assertJsonPath("forgiven", 600);
});

it("finds what is owed and what was collected in the search", function () {
  ($this->lend)(["category_id" => $this->category->id, "description" => "boletos"]);
  $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900, "description" => "cena",
    "shares" => [["person" => "Beto", "amount" => 600]]]);
  ($this->collect)();

  $found = fn(string $query) => collect($this->getJson("/search?$query")->assertOk()->json("data"));

  expect($found("type=lent")->pluck("type")->sort()->values()->all())->toBe(["collection", "lent", "lent"]);
  expect($found("q=beto&type=lent")->sole())->toMatchArray(["description" => "cena", "person" => "Beto", "pending" => 600]);
  expect($found("q=ana&type=lent")->firstWhere("type", "lent"))->toMatchArray(["pending" => 600, "paid" => 400, "source_name" => "bank", "category_name" => "A"]);
  expect($found("category_id={$this->category->id}")->pluck("type")->all())->toBe(["lent"]);
  expect($found("type=debts")->all())->toBe([]);

  // The shared expense says what of it is of others; the collection of 400 was of the loan, not of this part.
  expect($found("q=cena&type=expenses")->sole())->toMatchArray(["others" => 600, "others_pending" => 600])
    ->and($found("q=beto&type=lent")->sole())->not->toHaveKey("others");

  $this->postJson("/collections", ["debt_id" => $this->user->lent()->whereNotNull("expense_id")->sole()->id, "amount" => 250,
    "date" => "2026-10-20", "source_id" => $this->bank->id])->assertStatus(201);
  expect($found("q=cena&type=expenses")->sole())->toMatchArray(["others" => 600, "others_pending" => 350]);
});

it("tells the web what each row and form needs without asking again", function () {
  $expense = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900, "description" => "dinner",
    "category_id" => $this->category->id, "shares" => [["person" => "Ana", "amount" => 300]]])->json("id");
  ($this->lend)(["parts" => 2, "date" => "2026-10-20"]);
  ($this->collect)(["amount" => 1500, "date" => "2026-10-25"])->assertStatus(201);

  $data = $this->getJson("/data?date=2026-10-01")->assertOk()->json();
  $bank = $data["sources"][0];
  $share = collect($data["lent"])->firstWhere("expense_id", $expense);

  expect($bank["expenses"][0]["shares"][0])->toMatchArray(["person" => "Ana", "paid" => 300, "pending" => 0])
    ->and($bank["loans"][0])->toMatchArray(["parts" => 2, "forgiven" => null, "paid" => 1000, "pending" => 0])
    ->and($bank["collections"][0])->toMatchArray(["amount" => 1300, "excess" => 200])
    ->and($share)->toMatchArray(["description" => "dinner", "category_id" => $this->category->id]);
});

it("says which people are in use, so the clients do not offer to delete them", function () {
  ($this->lend)()->assertStatus(201);
  $this->user->people()->create(["name" => "Zoe"]);

  expect($this->getJson("/data?date=2026-10-01")->json("people.*.in_use"))->toBe([true, false]);
});

it("says which record each collection was for, so its form can tell what is left", function () {
  ($this->lend)()->assertStatus(201);
  $debt = $this->user->lent()->first();
  $this->postJson("/collections", ["debt_id" => $debt->id, "amount" => 100, "date" => "2026-10-05", "source_id" => $debt->source_id])->assertStatus(201);

  expect($this->getJson("/data?date=2026-10-01")->json("sources.*.collections.*.debt_id"))->toBe([$debt->id]);
});

it("keeps the income of an excess tied to its collection", function () {
  ($this->lend)()->assertStatus(201);
  $debt = $this->user->lent()->first();
  $body = ["debt_id" => $debt->id, "amount" => $debt->amount + 100, "date" => "2026-10-05", "source_id" => $debt->source_id];
  $id = $this->postJson("/collections", $body)->assertStatus(201)->json("id");
  $collection = $this->user->collections()->find($id);
  $income = $collection->income;

  expect($this->getJson("/data?date=2026-10-01")->json("sources.*.incomes.*.collection.id"))->toBe([$id, null]);

  $this->deleteJson("/incomes/{$income->id}")->assertStatus(400);
  $this->putJson("/incomes/{$income->id}", ["amount" => 500])->assertStatus(400);
  $this->putJson("/incomes/{$income->id}", ["date" => "2026-10-06"])->assertStatus(400);
  $this->putJson("/incomes/{$income->id}", ["amount" => 100, "date" => "2026-10-05", "description" => "Extra", "skip_budget" => true])->assertOk();

  $this->putJson("/collections/{$id}", ["amount" => $debt->amount + 250, "date" => "2026-10-07"])->assertOk();
  $after = $collection->fresh()->income;
  expect([$after->id, $after->amount, substr((string) $after->date, 0, 10), $after->description, $after->skip_budget])
    ->toBe([$income->id, 250.0, "2026-10-07", "Extra", true]);

  // The collection form can change its `skip_budget` too.
  $this->putJson("/collections/{$id}", ["skip_budget" => "nope"])->assertStatus(400);
  $this->putJson("/collections/{$id}", ["skip_budget" => false])->assertOk();
  expect($income->fresh()->skip_budget)->toBeFalse()
    ->and($this->getJson("/data?date=2026-10-01")->json("sources.*.collections.*.skip_budget"))->toBe([false]);

  $this->deleteJson("/collections/{$id}")->assertOk();
  expect($income->fresh())->toBeNull();

  $skipped = $this->postJson("/collections", $body + ["skip_budget" => true])->assertStatus(201)->json("id");
  expect($this->user->collections()->find($skipped)->income->skip_budget)->toBeTrue();
});

it("does not change the currency of a source with loans, collections or shared expenses", function (string $with) {
  $source = $this->user->sources()->create(["name" => "other"]);

  match ($with) {
    "loan" => ($this->lend)(["source_id" => $source->id])->assertStatus(201),
    "collection" => [($this->lend)(), ($this->collect)(["source_id" => $source->id])->assertStatus(201)],
    "share" => $this->postJson("/expenses", ["source_id" => $source->id, "date" => "2026-10-10", "amount" => 900,
      "shares" => [["person" => "Ana", "amount" => 600]]])->assertStatus(201),
  };

  $this->putJson("/sources/{$source->id}", ["currency" => "USD"])->assertStatus(400);
  // Sending the one it has is not a change.
  $this->putJson("/sources/{$source->id}", ["currency" => "MXN", "name" => "renamed"])->assertOk();
})->with(["loan", "collection", "share"]);

it("does not move a loan with something collected to another person", function () {
  $loan = ($this->lend)()->json("id");
  ($this->collect)();

  $this->putJson("/lent/{$loan}", ["person" => "Bob"])->assertStatus(400);
  $this->putJson("/lent/{$loan}", ["person" => "ana", "amount" => 900])->assertOk();
  expect($this->user->people()->count())->toBe(1);
});

it("keeps what was forgiven when two parts of an expense are merged", function () {
  $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900,
    "shares" => [["person" => "Ana", "amount" => 100], ["person" => "Anna", "amount" => 50]]])->assertStatus(201);
  [$ana, $anna] = $this->user->people()->orderBy("name")->pluck("id")->all();
  $share = $this->user->lent()->where("person_id", $ana)->sole();
  $this->postJson("/lent/{$share->id}/forgive", ["date" => "2026-11-01"])->assertOk();

  $this->postJson("/people/{$ana}/merge", ["into" => $anna])->assertOk();

  expect($this->user->lent()->sole()->only(["amount", "forgiven"]))->toEqual(["amount" => 150, "forgiven" => 100])
    ->and(($this->month)("2026-11")["owed"])->toBe(50);
});

it("only pays with a collection what is dated up to it", function () {
  $first = ($this->lend)(["amount" => 100, "date" => "2026-10-02"])->json("id");
  $id = ($this->collect)(["amount" => 150])->assertStatus(201)->json("id");
  ($this->lend)(["amount" => 80, "date" => "2026-11-10"]);

  $this->putJson("/collections/{$id}", ["amount" => 160])->assertOk()
    ->assertJsonPath("excess", 60)->assertJsonPath("items", [["debt_id" => $first, "amount" => 100]]);
  // Nothing was owed yet on that day.
  ($this->collect)()->assertStatus(400);
  // The same day counts.
  ($this->collect)(["date" => "2026-11-10"])->assertStatus(201)->assertJsonPath("items.0.amount", 80);
});

it("does not apply a collection anew when only its description changes", function () {
  $first = ($this->lend)(["amount" => 100, "date" => "2026-10-02"])->json("id");
  $id = ($this->collect)(["amount" => 150])->assertStatus(201)->json("id");
  // Written down later with an earlier date: applying anew would pay it first.
  ($this->lend)(["amount" => 80, "date" => "2026-10-01"]);

  // The web sends the whole form back.
  $this->putJson("/collections/{$id}", ["person" => "Ana", "amount" => 150, "date" => "2026-11-05", "source_id" => $this->bank->id, "description" => "abono"])
    ->assertOk()->assertJsonPath("excess", 50)->assertJsonPath("items", [["debt_id" => $first, "amount" => 100]]);

  expect(Collection::sole()->description)->toBe("abono")->and(Income::where("amount", 50)->sole()->description)->toBe("abono");
});

it("does not move a loan or a shared expense past a collection that pays it", function () {
  $loan = ($this->lend)()->json("id");
  $expense = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900,
    "shares" => [["person" => "Beto", "amount" => 600]]])->json("id");
  ($this->collect)();
  ($this->collect)(["person" => "Beto"]);

  $this->putJson("/lent/{$loan}", ["date" => "2026-11-06"])->assertStatus(400);
  $this->putJson("/expenses/{$expense}", ["date" => "2026-11-06"])->assertStatus(400);
  expect($this->user->lent()->pluck("date")->map(fn($date) => substr($date, 0, 10))->sort()->values()->all())->toBe(["2026-10-05", "2026-10-10"]);
  // The day of the collection still counts.
  $this->putJson("/lent/{$loan}", ["date" => "2026-11-05"])->assertOk();
  $this->putJson("/expenses/{$expense}", ["date" => "2026-11-05"])->assertOk();
});

it("converts a plain expense into a loan without changing any money", function () {
  $expense = $this->postJson("/expenses", ["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900, "description" => "boletos",
    "category_id" => $this->category->id])->json("id");
  $before = ($this->month)("2026-10");

  $loan = $this->postJson("/lent", ["from_expense_id" => $expense, "person" => "Ana"])->assertStatus(201)->json();
  $after = ($this->month)("2026-10");

  expect($loan)->toMatchArray(["person" => "Ana", "amount" => 900, "date" => "2026-10-10", "description" => "boletos",
    "source_id" => $this->bank->id, "category_id" => $this->category->id])
    ->and(Expense::find($expense))->toBeNull()
    ->and([$after["spent"], $after["balance"], $after["bank"], $after["owed"]])->toBe([$before["spent"], $before["balance"], $before["bank"], 900]);
});

it("refuses to convert what would move money or is not a plain expense of the user", function () {
  $make = fn(array $extra) => $this->postJson("/expenses",
    array_merge(["source_id" => $this->bank->id, "date" => "2026-10-10", "amount" => 900], $extra))->json("id");

  foreach ([["instalments" => 3], ["next" => true], ["amount" => -5], ["recurs_every" => 1], ["shares" => [["person" => "Ana", "amount" => 100]]]] as $extra) {
    $status = $this->postJson("/lent", ["from_expense_id" => $make($extra), "person" => "Ana"])->status();
    expect([array_key_first($extra), $status])->toBe([array_key_first($extra), 400]);
  }

  $plain = $make([]);
  $this->postJson("/lent", ["from_expense_id" => $plain])->assertStatus(400);
  Passport::actingAs(User::factory()->create());
  $this->postJson("/lent", ["from_expense_id" => $plain, "person" => "Ana"])->assertStatus(400);
  expect(Expense::find($plain))->not->toBeNull();
});
