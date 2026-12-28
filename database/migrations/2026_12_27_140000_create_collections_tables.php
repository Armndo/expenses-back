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
    // A loan is a `lent` record with no expense: the account it left (none for what was lent before it was recorded) and its category.
    Schema::table('debts', function (Blueprint $table) {
      $table->unsignedBigInteger("source_id")->nullable()->after("expense_id");
      $table->foreign("source_id")->references("id")->on("sources")->onUpdate("cascade");
      $table->unsignedBigInteger("category_id")->nullable()->after("source_id");
      $table->foreign("category_id")->references("id")->on("categories")->onUpdate("cascade");
      $table->index("source_id");
    });

    DB::statement("alter table debts add constraint debts_loan check ((source_id is null and category_id is null) or (direction = 'lent' and expense_id is null))");

    // A deposit of someone who owes: `amount` is what it pays of what they owe; what was over is the income in `income_id`.
    Schema::create('collections', function (Blueprint $table) {
      $table->id();
      $table->unsignedBigInteger("user_id");
      $table->foreign("user_id")->references("id")->on("users")->onUpdate("cascade")->onDelete("cascade");
      $table->unsignedBigInteger("person_id");
      $table->foreign("person_id")->references("id")->on("people")->onUpdate("cascade");
      // The record it was meant for; null when it was for the person, oldest first.
      $table->unsignedBigInteger("debt_id")->nullable();
      $table->foreign("debt_id")->references("id")->on("debts")->onUpdate("cascade")->nullOnDelete();
      $table->unsignedBigInteger("source_id");
      $table->foreign("source_id")->references("id")->on("sources")->onUpdate("cascade");
      $table->unsignedBigInteger("income_id")->nullable();
      $table->foreign("income_id")->references("id")->on("incomes")->onUpdate("cascade")->nullOnDelete();
      $table->float("amount");
      $table->date("date");
      $table->text("description")->nullable();
      $table->timestampsTz(2);
      $table->index("user_id");
      $table->index("source_id");
    });

    DB::statement("alter table collections add constraint collections_amount_positive check (amount > 0)");

    Schema::create('collection_items', function (Blueprint $table) {
      $table->id();
      $table->unsignedBigInteger("collection_id");
      $table->foreign("collection_id")->references("id")->on("collections")->onUpdate("cascade")->onDelete("cascade");
      // No action on delete: what has been collected is not deleted from under it.
      $table->unsignedBigInteger("debt_id");
      $table->foreign("debt_id")->references("id")->on("debts")->onUpdate("cascade");
      $table->float("amount");
      $table->index("collection_id");
      $table->index("debt_id");
    });
  }

  /**
  * Reverse the migrations.
  */
  public function down(): void
  {
    Schema::dropIfExists('collection_items');
    Schema::dropIfExists('collections');
    DB::statement("alter table debts drop constraint if exists debts_loan");

    Schema::table('debts', function (Blueprint $table) {
      $table->dropForeign(["source_id"]);
      $table->dropForeign(["category_id"]);
      $table->dropIndex(["source_id"]);
      $table->dropColumn(["source_id", "category_id"]);
    });
  }
};
