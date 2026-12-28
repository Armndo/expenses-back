<?php

use App\Models\Debt;
use App\Models\Person;
use App\Models\User;
use Laravel\Passport\Passport;

beforeEach(function () {
  $this->user = User::factory()->create();
  Passport::actingAs($this->user);

  $this->debt = fn(string $person, array $more = []) => $this->postJson("/debts", ["person" => $person, "amount" => 600, "date" => "2026-11-10", ...$more])
    ->assertStatus(201)->json();
});

it("makes one person per name, however it is written", function () {
  $first = ($this->debt)("Beto");
  $second = ($this->debt)("  beto ");

  expect($second["person"])->toBe("Beto")->and($second["person_id"])->toBe($first["person_id"])->and(Person::count())->toBe(1);
});

it("keeps the people of each user apart", function () {
  ($this->debt)("Beto");
  Passport::actingAs(User::factory()->create());
  ($this->debt)("Beto");

  expect(Person::count())->toBe(2);
});

it("lists everyone in /data by name, also with no debt that month", function () {
  ($this->debt)("Zoe");
  ($this->debt)("ana", ["date" => "2027-03-01"]);

  expect($this->getJson("/data?date=2026-01-01")->assertOk()->json("people.*.name"))->toBe(["ana", "Zoe"]);
});

it("renames a person in all their debts, but not to the name of another", function () {
  $larry = ($this->debt)("Larry")["person_id"];
  ($this->debt)("Ana");

  $this->putJson("/people/{$larry}", ["name" => "ana"])->assertStatus(400);
  $this->putJson("/people/{$larry}", ["name" => " "])->assertStatus(400);
  $this->putJson("/people/{$larry}", ["name" => "larry G"])->assertOk()->assertJsonPath("name", "larry G");

  expect(collect(debtList($this->user))->pluck("person")->all())->toContain("larry G");
});

it("merges two people into one", function () {
  $from = ($this->debt)("Larri")["person_id"];
  $into = ($this->debt)("Larry")["person_id"];

  $this->postJson("/people/{$from}/merge", ["into" => $from])->assertStatus(400);
  $this->postJson("/people/{$from}/merge", ["into" => $into])->assertOk()->assertExactJson(["id" => $into, "name" => "Larry"]);

  expect(Person::count())->toBe(1)->and(Debt::where("person_id", $into)->count())->toBe(2);
});

it("deletes only a person with no debts, and only their own", function () {
  $debt = ($this->debt)("Larry");

  $this->deleteJson("/people/{$debt['person_id']}")->assertStatus(400);
  $this->deleteJson("/debts/{$debt['id']}")->assertOk();

  Passport::actingAs(User::factory()->create());
  $this->deleteJson("/people/{$debt['person_id']}")->assertStatus(400);

  Passport::actingAs($this->user);
  $this->deleteJson("/people/{$debt['person_id']}")->assertOk();

  expect(Person::count())->toBe(0);
});

it("suggests the next part from what is left", function () {
  $source = $this->user->sources()->create(["name" => "bank"]);
  $debt = ($this->debt)("Larry", ["parts" => 6]);

  expect($debt["next_part"])->toBe(["number" => 1, "amount" => 100]);

  $source->expenses()->create(["date" => "2026-11-11", "amount" => 150, "debt_id" => $debt["id"]]);

  expect(debtList($this->user)[0]["next_part"])->toBe(["number" => 2, "amount" => 90]);
});

it("has no next part without parts, and refuses parts that are not a whole number", function () {
  expect(($this->debt)("Larry")["next_part"])->toBeNull();

  foreach ([0, -1, 1.5, "a"] as $parts) {
    $this->postJson("/debts", ["person" => "Larry", "amount" => 600, "date" => "2026-11-10", "parts" => $parts])->assertStatus(400);
  }
});
