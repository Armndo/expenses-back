<?php

use App\Models\Debt;
use App\Models\Expense;
use App\Models\User;
use Laravel\Passport\Passport;

beforeEach(function () {
  $this->user = User::factory()->create();
  Passport::actingAs($this->user);
  $this->card = $this->user->sources()->create(["name" => "card", "cutoff" => 10]);

  $this->dinner = fn(array $more = []) => [
    "source_id" => $this->card->id, "date" => "2026-11-12", "amount" => 900, "description" => "dinner",
    "shares" => [["person" => "Ana", "amount" => 300], ["person" => "Beto", "amount" => 300]], ...$more,
  ];
  $this->buy = fn(array $more = []) => $this->postJson("/expenses", ($this->dinner)($more));
});

it("records what each person owes of the expense, and gives it back with the expense", function () {
  $response = ($this->buy)()->assertStatus(201);

  expect($response->json("shares.*.person"))->toBe(["Ana", "Beto"])->and($response->json("shares.*.amount"))->toBe([300, 300]);
  expect($this->user->lent()->count())->toBe(2)->and($this->user->debts()->count())->toBe(0);
  expect($this->getJson("/data?date=2026-11-01")->json("sources.0.expenses.0.shares.1.person"))->toBe("Beto");
});

it("does not move any money, and is not something the user owes", function () {
  $expense = $this->postJson("/expenses", ($this->dinner)(["shares" => []]))->json();
  $money = function () {
    $data = $this->getJson("/data?date=2026-11-01")->json();

    return [collect($data["summary"])->except("pending_lent")->all(), $data["categories"], $data["debts"]];
  };
  // What is owed to the user is told, and changes nothing else.
  $history = fn() => collect($this->getJson("/history")->json("months"))->map(fn($row) => collect($row)->except("pending_lent")->all())->all();
  [$before, $months] = [$money(), $history()];

  $this->putJson("/expenses/{$expense['id']}", ["shares" => ($this->dinner)()["shares"]])->assertOk();

  expect($money())->toBe($before)->and($history())->toBe($months);
  expect($this->getJson("/search?type=debts")->json("data"))->toBe([]);
});

it("keeps the record of who stays when the parts change, and follows the date", function () {
  $id = ($this->buy)()->json("id");
  $ana = $this->user->lent()->orderBy("id")->first()->id;

  $this->putJson("/expenses/{$id}", ["shares" => [["person" => "ana", "amount" => 450]]])->assertOk()->assertJsonCount(1, "shares");
  $this->putJson("/expenses/{$id}", ["date" => "2026-11-20"])->assertOk();

  $record = $this->user->lent()->sole();
  expect([$record->id, $record->amount, substr((string) $record->date, 0, 10)])->toBe([$ana, 450.0, "2026-11-20"]);

  $this->putJson("/expenses/{$id}", ["shares" => []])->assertOk()->assertJsonPath("shares", []);
  expect(Debt::count())->toBe(0);
});

it("refuses parts that do not fit the expense", function () {
  foreach ([
    ["shares" => [["person" => "Ana", "amount" => 901]]],
    ["shares" => [["person" => "Ana", "amount" => 0]]],
    ["shares" => [["person" => " ", "amount" => 10]]],
    ["shares" => [["person" => "Ana", "amount" => 10], ["person" => "ana ", "amount" => 10]]],
    ["shares" => "Ana"],
    ["recurs_every" => 1],
    ["amount" => -900],
  ] as $wrong) {
    ($this->buy)($wrong)->assertStatus(400);
  }

  $dollars = $this->user->sources()->create(["name" => "dollars", "currency" => "USD"]);
  ($this->buy)(["source_id" => $dollars->id])->assertStatus(400);

  expect(Expense::count())->toBe(0)->and(Debt::count())->toBe(0);
});

it("does not let a later change leave the parts out of place", function () {
  $id = ($this->buy)()->json("id");
  $dollars = $this->user->sources()->create(["name" => "dollars", "currency" => "USD"]);

  foreach ([["amount" => 500], ["recurs_every" => 1], ["source_id" => $dollars->id]] as $change) {
    $this->putJson("/expenses/{$id}", $change)->assertStatus(400);
  }

  $this->postJson("/debts", ["from_expense_id" => $id, "person" => "Larry"])->assertStatus(400);
});

it("lets an instalment purchase be shared", function () {
  ($this->buy)(["instalments" => 3])->assertStatus(201)->assertJsonCount(2, "shares");
});

it("does not let a share be paid, edited or deleted as a debt of the user", function () {
  ($this->buy)();
  $share = $this->user->lent()->first();

  $this->postJson("/expenses", ["source_id" => $this->card->id, "date" => "2026-11-13", "amount" => 1, "debt_id" => $share->id])->assertStatus(400);
  $this->putJson("/debts/{$share->id}", ["amount" => 1])->assertStatus(400);
  $this->deleteJson("/debts/{$share->id}")->assertStatus(400);
});

it("removes the parts with the expense, and joins them when two people are merged", function () {
  $id = ($this->buy)()->json("id");
  [$ana, $beto] = $this->user->lent()->orderBy("id")->pluck("person_id")->all();

  $this->postJson("/people/{$beto}/merge", ["into" => $ana])->assertOk();
  expect($this->user->lent()->sole()->amount)->toBe(600.0);

  $this->deleteJson("/expenses/{$id}")->assertOk();
  expect(Debt::count())->toBe(0);
});

it("takes a person by id, so an old name does not create them again", function () {
  $this->postJson("/debts", ["person" => "Ana", "amount" => 10, "date" => "2026-11-10"])->assertStatus(201);
  $ana = $this->user->people()->sole();
  $this->putJson("/people/{$ana->id}", ["name" => "Ana G"])->assertOk();

  ($this->buy)(["shares" => [["person_id" => $ana->id, "person" => "Ana", "amount" => 300]]])->assertStatus(201)->assertJsonPath("shares.0.person", "Ana G");
  $this->postJson("/debts", ["person_id" => $ana->id, "amount" => 10, "date" => "2026-11-10"])->assertStatus(201)->assertJsonPath("person", "Ana G");

  expect($this->user->people()->count())->toBe(1);
});

it("refuses a person id that is not the user's, and the same person twice by id and by name", function () {
  $other = User::factory()->create()->people()->create(["name" => "Zoe"]);
  $ana = $this->user->people()->create(["name" => "Ana"]);

  foreach ([[["person_id" => $other->id, "amount" => 10]], [["person_id" => "a", "amount" => 10]], [["person_id" => $ana->id, "amount" => 10], ["person" => "ana", "amount" => 10]]] as $shares) {
    ($this->buy)(["shares" => $shares])->assertStatus(400);
  }

  $this->postJson("/debts", ["person_id" => $other->id, "person" => "Ana", "amount" => 10, "date" => "2026-11-10"])->assertStatus(400);
});
