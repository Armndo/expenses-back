<?php

use App\Http\Controllers\AppController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\LentController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\IncomeController;
use App\Http\Controllers\PeriodController;
use App\Http\Controllers\RateController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SourceController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::post("login", [UserController::class, "login"]);

Route::middleware("auth:api")->group(function() {
  Route::controller(UserController::class)->group(function() {
    Route::post("logout", "logout");
    Route::get("info", "info");
  });

  Route::get("data", AppController::class);
  Route::get("history", HistoryController::class);
  Route::get("period", PeriodController::class);
  Route::get("search", SearchController::class);

  Route::controller(ExpenseController::class)->group(function() {
    Route::post("expenses", "store");
    Route::put("expenses/{expense_id}", "update");
    Route::delete("expenses/{expense_id}", "destroy");
  });

  Route::controller(DebtController::class)->group(function() {
    Route::post("debts", "store");
    Route::put("debts/{debt_id}", "update");
    Route::delete("debts/{debt_id}", "destroy");
  });

  Route::controller(LentController::class)->group(function() {
    Route::post("lent", "store");
    Route::put("lent/{lent_id}", "update");
    Route::delete("lent/{lent_id}", "destroy");
    Route::post("lent/{lent_id}/forgive", "forgive");
    Route::delete("lent/{lent_id}/forgive", "unforgive");
  });

  Route::controller(CollectionController::class)->group(function() {
    Route::post("collections", "store");
    Route::put("collections/{collection_id}", "update");
    Route::delete("collections/{collection_id}", "destroy");
  });

  Route::controller(PersonController::class)->group(function() {
    Route::put("people/{person_id}", "update");
    Route::post("people/{person_id}/merge", "merge");
    Route::delete("people/{person_id}", "destroy");
  });

  Route::controller(IncomeController::class)->group(function() {
    Route::post("incomes", "store");
    Route::put("incomes/{income_id}", "update");
    Route::delete("incomes/{income_id}", "destroy");
  });

  Route::controller(TransferController::class)->group(function() {
    Route::post("transfers", "store");
    Route::put("transfers/{transfer_id}", "update");
    Route::delete("transfers/{transfer_id}", "destroy");
  });

  Route::controller(SourceController::class)->group(function() {
    Route::post("sources", "store");
    Route::put("sources/{source_id}", "update");
  });
  Route::controller(CategoryController::class)->group(function() {
    Route::post("categories", "store");
    Route::put("categories/{category_id}", "update");
  });
  Route::put("rates/{currency}", [RateController::class, "update"]);

  Route::controller(SettingController::class)->group(function() {
    Route::get("settings", "show");
    Route::put("settings", "update");
  });
});
