<?php

namespace App\View\Components;

use App\Models\Notification;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class TaskNotifications extends Component
{
    public Collection $notifications;

    public int $unreadCount;

    public function __construct()
    {
        $user = auth()->user();
        $userId = $user?->id;

        if (! $userId || ! $user->currentTeam)
        {
            $this->notifications = collect();
            $this->unreadCount = 0;

            return;
        }

        $this->notifications = Notification::query()
            ->forRecipientUser($userId)
            ->with(['type', 'contact'])
            ->latest()
            ->limit(15)
            ->get();

        $this->unreadCount = Notification::query()->forRecipientUser($userId)->unread()->count();
    }

    public function render()
    {
        return view('components.task-notifications');
    }
}
