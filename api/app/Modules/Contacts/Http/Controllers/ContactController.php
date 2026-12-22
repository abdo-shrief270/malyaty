<?php

namespace App\Modules\Contacts\Http\Controllers;

use App\Modules\Contacts\Actions\DeleteContact;
use App\Modules\Contacts\Actions\SaveContact;
use App\Modules\Contacts\Http\Requests\ListContactsRequest;
use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Contacts\Http\Resources\ContactResource;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\BaseTotals;
use App\Modules\Contacts\Support\ContactBalances;
use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ContactController
{
    public function index(ListContactsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Contact::class);

        $query = Contact::query()->orderBy('name_key');
        if (Gate::allows('viewAny', Due::class)) {
            ContactBalances::load($query);
        }
        if (($search = $request->search()) !== null) {
            $query->search($search);
        }
        if (($role = $request->role()) !== null) {
            $query->where('is_'.$role, true);
        }
        if (($archived = $request->isArchived()) !== null) {
            $query->where('is_archived', $archived);
        }

        return PrivateQuery::run(fn () => CursorPage::respond($query, $request, ContactResource::class));
    }

    public function show(string $id): ContactResource
    {
        $contact = Contact::query()->findOrFail($id);
        Gate::authorize('view', $contact);

        return new ContactResource($contact);
    }

    public function store(SaveContactRequest $request, SaveContact $save): JsonResponse
    {
        Gate::authorize('create', Contact::class);

        return (new ContactResource($save->handle(null, $request->fields())))->response()->setStatusCode(201);
    }

    public function update(SaveContactRequest $request, string $id, SaveContact $save): ContactResource
    {
        $contact = Contact::query()->findOrFail($id);
        Gate::authorize('update', $contact);

        return new ContactResource($save->handle($contact, $request->fields()));
    }

    public function destroy(string $id, DeleteContact $delete): Response
    {
        $contact = Contact::query()->findOrFail($id);
        Gate::authorize('delete', $contact);
        $delete->handle($contact);

        return response()->noContent();
    }

    public function balance(string $id, BaseTotals $totals): JsonResponse
    {
        $contact = Contact::query()->findOrFail($id);
        Gate::authorize('view', $contact);
        Gate::authorize('viewAny', Due::class);

        $balance = $contact->openBalance();
        $inBase = $totals->of($balance);

        return new JsonResponse(['data' => [
            'contact_id' => $contact->id,
            ...$balance,
            'in_base' => [
                ...$inBase['totals'],
                'net' => $inBase['totals'][Due::RECEIVABLE]->minus($inBase['totals'][Due::PAYABLE]),
                'is_converted' => $inBase['is_converted'],
                'unconverted_currencies' => $inBase['unconverted_currencies'],
            ],
        ]]);
    }
}
