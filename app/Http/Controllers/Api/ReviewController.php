<?php

namespace App\Http\Controllers\Api;

use App\Enums\ReviewTarget;
use App\Helpers\Helpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveReviewRequest;
use App\Models\ReviewComment;
use App\Models\ReviewItem;
use App\Models\ServiceSync;
use App\Models\User;
use App\Services\ReviewBoard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReviewController extends Controller
{
    public function __construct(private readonly ReviewBoard $board) {}

    public function inbox(Request $request): JsonResponse
    {
        $user = $request->user();
        $inbox = $this->board->inbox($user);
        $types = $slugs = $pins = [];

        foreach (ReviewTarget::cases() as $type)
        {
            if ($type->availableTo($user))
            {
                $types[$type->value] = $type->label();
                $slugs[$type->model()] = $type->value;
            }
        }
        foreach ($inbox['pins'] as $key => $reviewId)
        {
            [$model, $id] = explode(':', $key, 2);
            if (isset($slugs[$model]))
            {
                $pins[$slugs[$model].':'.$id] = $reviewId;
            }
        }

        return response()->json(['data' => [
            'user_id' => $user->id,
            'team_id' => $user->currentTeam->id,
            'open' => $inbox['open'],
            'alerts' => $inbox['alerts'],
            'pins' => (object) $pins,
            'types' => (object) $types,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $view = $request->query('view');
        $items = $this->board->items($user, $view === 'history', $view === 'alerts');

        return response()->json(['data' => $items->values()->map(
            fn (ReviewItem $item): array => $this->formatReview($user, $item, $this->formatTarget($item->reviewable)),
        )]);
    }

    public function create(Request $request, ReviewTarget $type, int $id): JsonResponse
    {
        $user = $request->user();
        $target = $this->board->target($user, $type, $id);

        return $this->form($user, $target, $this->board->existing($user, $target));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $item = $this->board->find($user, $id);

        return $this->form($user, $item->reviewable, $item);
    }

    public function store(SaveReviewRequest $request, ReviewTarget $type, int $id): JsonResponse
    {
        $user = $request->user();
        $target = $this->board->target($user, $type, $id);
        $item = $this->board->pin($user, $target, $request->validated());

        return response()->json(['data' => [
            'id' => $item->id,
            'created' => $item->wasRecentlyCreated,
        ]], $item->wasRecentlyCreated ? 201 : 200);
    }

    public function update(SaveReviewRequest $request, int $id): JsonResponse
    {
        $item = $this->board->update($request->user(), $id, $request->validated());

        return response()->json(['data' => [
            'id' => $item->id,
            'resolved' => $item->status === 'resolved',
        ]]);
    }

    public function read(Request $request, int $id): Response
    {
        $this->board->read($request->user(), $id);

        return response()->noContent();
    }

    private function form(User $user, Model $target, ?ReviewItem $item): JsonResponse
    {
        $item?->load('responsible:id,name', 'creator:id,name', 'comments.author:id,name');
        $source = $this->formatTarget($target);
        $review = $item ? $this->formatReview($user, $item, $source) : null;
        $assignees = [];
        if (! $review || $review['owner'])
        {
            foreach ($this->board->assignees($user, $target) as $id => $name)
            {
                $assignees[] = ['id' => (int) $id, 'name' => $name];
            }
        }

        return response()->json(['data' => ['target' => $source, 'item' => $review, 'assignees' => $assignees]]);
    }

    /** @return array{type: string, id: int, label: string, title: string, url: string, amount?: string} */
    private function formatTarget(Model $target): array
    {
        $type = ReviewTarget::forModel($target);
        $data = [
            'type' => $type->value,
            'id' => $target->id,
            'label' => $type->label(),
            'title' => $type->title($target),
            'url' => $type->url($target),
        ];
        if ($target instanceof ServiceSync && $target->amount_total !== null)
        {
            $data['amount'] = trim(Helpers::formatDecimal((float) $target->amount_total).' '.strtoupper((string) $target->price_currency));
        }

        return $data;
    }

    private function formatReview(User $user, ReviewItem $item, array $target): array
    {
        $editable = $item->status !== 'resolved' && $item->editableBy($user);
        $data = [
            'id' => $item->id,
            'target' => $target,
            'creator' => ['id' => (int) $item->creator_id, 'name' => (string) $item->creator?->name],
            'responsible' => ['id' => (int) $item->responsible_id, 'name' => (string) $item->responsible?->name],
            'note' => $item->note,
            'shared' => $item->shared,
            'status' => $item->status,
            'priority' => $item->priority,
            'remind_at' => $item->remind_at?->toISOString(),
            'created_at' => $item->created_at->toISOString(),
            'updated_at' => $item->updated_at->toISOString(),
            'resolved_at' => $item->resolved_at?->toISOString(),
            'editable' => $editable,
            'owner' => $editable && (int) $item->creator_id === $user->id,
            'has_alert' => $item->hasAlertFor($user),
            'comments_count' => (int) ($item->comments_count ?? $item->comments->count()),
        ];
        if ($item->relationLoaded('comments'))
        {
            $data['comments'] = $item->comments->map(fn (ReviewComment $comment): array => [
                'id' => $comment->id,
                'author' => (string) $comment->author?->name,
                'body' => $comment->body,
                'created_at' => $comment->created_at->toISOString(),
            ]);
        }

        return $data;
    }
}
