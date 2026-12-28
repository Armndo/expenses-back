<?php

use App\Models\Expense;
use App\Models\Source;
use App\Models\User;
use Laravel\Passport\Passport;

function instalmentOf(string $month, array $attributes = []): ?array {
  $user = User::factory()->create();
  $source = Source::factory()->for($user)->create(["cutoff" => null]);
  Expense::factory()->for($source)->instalments(3)->on("2026-01-31")->create($attributes);
  Passport::actingAs($user);

  return test()->getJson("/data?date=$month-01")->assertOk()->json("sources.0.instalments.0");
}

it("says the date of the share that bills in each month, without overflowing a shorter one", function () {
  expect(instalmentOf("2026-01")["occurrence_date"])->toBe("2026-01-31")
    ->and(instalmentOf("2026-02")["occurrence_date"])->toBe("2026-02-28")
    ->and(instalmentOf("2026-03")["occurrence_date"])->toBe("2026-03-31");
});

it("counts from the first billed month when it was billed next period", function () {
  expect(instalmentOf("2026-02", ["next" => true])["occurrence_date"])->toBe("2026-01-31");
});
