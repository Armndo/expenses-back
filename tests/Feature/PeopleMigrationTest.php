<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

// Postgres rolls back schema changes too, so the migration runs both ways inside the transaction of the test.
it("turns the names of the debts into people, one per name, and back", function () {
  $user = User::factory()->create();
  $migration = require database_path("migrations/2026_12_27_120000_create_people_table.php");
  // The later migrations of the same tables come off first and go back on at the end.
  $later = array_map(fn($file) => require database_path("migrations/$file"), ["2026_12_27_130000_add_lent_to_debts_table.php", "2026_12_27_140000_create_collections_tables.php", "2026_12_27_150000_add_forgiven_to_debts_table.php"]);
  $later[2]->down();
  $later[1]->down();
  $later[0]->down();
  $migration->down();

  foreach (["Larry", " larry ", "Beto"] as $name) {
    DB::table("debts")->insert(["user_id" => $user->id, "person" => $name, "amount" => 100, "date" => "2026-11-10"]);
  }

  $migration->up();

  $rows = fn() => DB::table("debts")->join("people", "people.id", "debts.person_id")->where("debts.user_id", $user->id)->orderBy("debts.id")->pluck("people.name")->all();

  expect($rows())->toBe(["Larry", "Larry", "Beto"])->and(DB::table("people")->where("user_id", $user->id)->count())->toBe(2);

  $migration->down();

  expect(DB::table("debts")->where("user_id", $user->id)->orderBy("id")->pluck("person")->all())->toBe(["Larry", "Larry", "Beto"]);

  $migration->up();
  $later[0]->up();
  $later[1]->up();
  $later[2]->up();
});
