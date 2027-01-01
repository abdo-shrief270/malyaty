<?php

namespace App\Modules\CreditCards\Http\Controllers;

use App\Modules\CreditCards\Actions\RecordSuggestion;
use App\Modules\CreditCards\Http\Requests\RecordSuggestionRequest;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\CreditCards\Support\Suggestions;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

final class CardSuggestionController
{
    public function __construct(private readonly Cards $cards) {}

    public function index(string $id, Suggestions $suggestions): JsonResponse
    {
        Gate::authorize('viewAny', CreditCard::class);

        return response()->json(['data' => array_map(fn (array $one): array => Arr::except($one, 'ref'), $suggestions->of($this->cards->account($id)))]);
    }

    public function store(RecordSuggestionRequest $request, string $id, RecordSuggestion $record): JsonResponse
    {
        Gate::authorize('viewAny', CreditCard::class);
        Gate::authorize('create', Transaction::class);
        $transaction = $record->handle($this->cards->account($id), $request->string('kind')->toString(), $request->statementId(), $request->taken());

        return response()->json(['data' => ['transaction_id' => $transaction->id, 'status' => $transaction->status]], 201);
    }
}
