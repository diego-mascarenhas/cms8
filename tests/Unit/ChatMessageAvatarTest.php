<?php

namespace Tests\Unit;

use App\Models\User;
use App\Support\ChatMessageAvatar;
use Tests\TestCase;

class ChatMessageAvatarTest extends TestCase
{
    public function test_for_user_falls_back_to_initials_when_no_photo(): void
    {
        $user = new User([
            'name' => 'Diego Mascarenhas',
            'email' => 'diego@example.com',
        ]);

        $avatar = ChatMessageAvatar::forUser($user);

        $this->assertSame('DM', $avatar['initials']);
    }

    public function test_for_user_keeps_initials_when_a_profile_photo_is_present(): void
    {
        $user = new User([
            'name' => 'Diego Mascarenhas',
            'email' => 'diego@example.com',
            'profile_photo_path' => 'profile-photos/diego.jpg',
        ]);

        $avatar = ChatMessageAvatar::forUser($user);

        $this->assertSame('DM', $avatar['initials']);
        $this->assertArrayHasKey('label_class', $avatar);
    }

    public function test_for_assistant_uses_robot_icon(): void
    {
        $avatar = ChatMessageAvatar::forAssistant();

        $this->assertSame('robot', $avatar['icon']);
        $this->assertSame('bg-label-info', $avatar['label_class']);
    }
}
