<?php

namespace App\Http\Controllers;

use App\Enums\ReviewTarget;
use App\Http\Requests\SaveReviewRequest;
use App\Models\ReviewItem;
use App\Models\User;
use App\Services\ReviewBoard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ReviewController extends Controller
{
    public function __construct(private readonly ReviewBoard $board) {}

    public function index(Request $request): View
    {
        $alerts = $request->query('view') === 'alerts';
        $history = $request->query('view') === 'history';
        $items = $this->board->items($request->user(), $history, $alerts);

        return view('review.index', compact('items', 'history', 'alerts'));
    }

    public function create(Request $request, ReviewTarget $type, int $id): View
    {
        $user = $request->user();
        $target = $this->board->target($user, $type, $id);

        return $this->form($user, $target, $this->board->existing($user, $target));
    }

    public function show(Request $request, int $id): View
    {
        $item = $this->board->find($request->user(), $id);

        return $this->form($request->user(), $item->reviewable, $item);
    }

    private function form(User $user, Model $target, ?ReviewItem $item): View
    {
        $type = ReviewTarget::forModel($target);
        $editable = ! $item || ($item->status !== 'resolved' && $item->editableBy($user));
        $owner = $editable && (! $item || (int) $item->creator_id === $user->id);
        $members = $owner ? $this->board->assignees($user, $target) : collect();
        $item?->load('responsible:id,name', 'creator:id,name', 'comments.author:id,name');

        return view('review.modal', compact('item', 'target', 'type', 'owner', 'editable', 'members'));
    }

    public function store(SaveReviewRequest $request, ReviewTarget $type, int $id): JsonResponse
    {
        $target = $this->board->target($request->user(), $type, $id);
        $item = $this->board->pin($request->user(), $target, $request->validated());

        return response()->json([
            'id' => $item->id,
            'created' => $item->wasRecentlyCreated,
            'open' => $this->board->inbox($request->user())['open'],
        ], $item->wasRecentlyCreated ? 201 : 200);
    }

    public function update(SaveReviewRequest $request, int $id): JsonResponse
    {
        $item = $this->board->update($request->user(), $id, $request->validated());

        return response()->json([
            'id' => $item->id,
            'resolved' => $item->status === 'resolved',
            'open' => $this->board->inbox($request->user())['open'],
        ]);
    }

    public function read(Request $request, int $id): Response
    {
        $this->board->read($request->user(), $id);

        return response()->noContent();
    }
}
