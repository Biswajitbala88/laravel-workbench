<?php

namespace App\Support;

/**
 * Sanctum token abilities (scopes).
 *
 * Login/register tokens get ['*'] (everything the USER is allowed to do).
 * A scoped token, e.g. for a reporting script, gets only what it needs, so a
 * leaked token can't place orders or edit the catalogue.
 *
 * Abilities only ever NARROW a token: policies and gates still decide what
 * the user may do. A customer's token with "products:write" still gets a 403.
 */
enum TokenAbility: string
{
    case ProductsWrite = 'products:write';
    case OrdersRead = 'orders:read';
    case OrdersWrite = 'orders:write';
    case ReportsRead = 'reports:read';
    case QueuesManage = 'queues:manage';

    /**
     * Never grantable: only a full-access ('*') token can create or revoke
     * tokens, so a scoped token can't mint itself a broader one.
     */
    case TokensManage = 'tokens:manage';

    /**
     * Abilities a client may request for a new scoped token.
     *
     * @return array<int, string>
     */
    public static function grantable(): array
    {
        return array_values(array_map(
            fn (self $ability) => $ability->value,
            array_filter(self::cases(), fn (self $ability) => $ability !== self::TokensManage),
        ));
    }

    /** Route middleware: the token must have this ability. */
    public function middleware(): string
    {
        return 'abilities:'.$this->value;
    }
}
