<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('customer.{customerId}', function (User $user, string $customerId) {
    return $user->hasRole('customer') && $user->customer?->id === $customerId;
});

Broadcast::channel('users.{id}', function (User $user, string $id): bool {
    return $user->isActive() && (string) $user->id === (string) $id;
});
