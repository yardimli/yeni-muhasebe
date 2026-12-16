<?php
declare(strict_types=1);

// Common typography from copied titles and electronic invoices has no Latin-5 equivalent.
function database_plain_punctuation(string $text): string
{
    return strtr($text, [
        '’'=>"'", '‘'=>"'", 'ʼ'=>"'", '“'=>'"', '”'=>'"', '„'=>'"',
        '–'=>'-', '—'=>'-', '‑'=>'-', '…'=>'...', "\u{202F}"=>' ', "\u{00A0}"=>' ',
    ]);
}

// Expressions come from the schema or fixed SQL. Search terms remain bound parameters.
function database_like(string $expression): string
{
    return "REPLACE(REPLACE(CONVERT($expression USING utf8mb4), '’', CHAR(39)), '‘', CHAR(39)) COLLATE utf8mb4_turkish_ci LIKE ?";
}
