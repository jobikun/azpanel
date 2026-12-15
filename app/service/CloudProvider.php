<?php
namespace app\service;

interface CloudProvider
{
    /** identity for account verification: email, username, optional status */
    public function profile(): array;

    /** Read-only. Collections return a flat list of provider-native objects. */
    public function query(string $resource, array $params = []): array;

    /** Mutations only. Return provider object / [] on empty success. */
    public function mutate(string $action, array $params): array;
}
