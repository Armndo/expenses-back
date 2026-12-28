<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
  /**
  * Run the migrations.
  */
  public function up(): void
  {
    // The people of the debts (phase 3.10b, stage 2): what is owed is totalled by person, so the name stops being free text.
    Schema::create('people', function (Blueprint $table) {
      $table->id();
      $table->unsignedBigInteger("user_id");
      $table->foreign("user_id")->references("id")->on("users")->onUpdate("cascade")->onDelete("cascade");
      $table->string("name");
      $table->timestampsTz(2);
    });

    DB::statement("create unique index people_user_name on people (user_id, lower(name))");

    Schema::table('debts', function (Blueprint $table) {
      $table->unsignedBigInteger("person_id")->nullable()->after("user_id");
      // In how many parts it is paid, only to suggest the amount of the next payment.
      $table->unsignedSmallInteger("parts")->nullable()->after("amount");
    });

    // One person per name, however it was capitalized or spaced; the spelling of the first debt stays.
    DB::statement("insert into people (user_id, name, created_at, updated_at)
      select distinct on (user_id, lower(btrim(person))) user_id, btrim(person), now(), now() from debts order by user_id, lower(btrim(person)), id");
    DB::statement("update debts set person_id = people.id from people where people.user_id = debts.user_id and lower(people.name) = lower(btrim(debts.person))");
    DB::statement("alter table debts alter column person_id set not null");
    DB::statement("alter table debts add constraint debts_parts_positive check (parts is null or parts > 0)");

    Schema::table('debts', function (Blueprint $table) {
      // No action on delete (not restrict), so deleting a user can take both.
      $table->foreign("person_id")->references("id")->on("people")->onUpdate("cascade");
      $table->index("person_id");
      $table->dropColumn("person");
    });
  }

  /**
  * Reverse the migrations.
  */
  public function down(): void
  {
    Schema::table('debts', fn(Blueprint $table) => $table->string("person")->nullable());

    DB::statement("update debts set person = people.name from people where people.id = debts.person_id");
    DB::statement("alter table debts alter column person set not null");
    DB::statement("alter table debts drop constraint if exists debts_parts_positive");

    Schema::table('debts', function (Blueprint $table) {
      $table->dropForeign(["person_id"]);
      $table->dropIndex(["person_id"]);
      $table->dropColumn(["person_id", "parts"]);
    });

    Schema::dropIfExists('people');
  }
};
