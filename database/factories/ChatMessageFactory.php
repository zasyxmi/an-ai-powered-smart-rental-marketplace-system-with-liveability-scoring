<?php

namespace Database\Factories;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatMessage>
 */
class ChatMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chat_thread_id' => ChatThread::factory(),
            'sender_id' => fn (array $attributes): int => ChatThread::findOrFail($attributes['chat_thread_id'])->rentalApplication->tenantProfile->user_id,
            'message' => fake()->randomElement(['Terima kasih. Is Saturday morning available for a viewing?', 'Could you confirm the initial rent and deposit amount?', 'I will keep the shared kitchen clean.']),
            'message_type' => 'text',
        ];
    }
}
