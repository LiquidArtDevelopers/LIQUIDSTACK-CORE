<?php
declare(strict_types=1);
// Accounts is optional and independent of Admin, Blog and Commerce.
// Configure native project pages and its typed provider factory before use.
return [
    'path' => '/_liquidstack/accounts',
    'database' => ['connection' => 'liquidstack', 'table_prefix' => 'ls_accounts_'],
    'public_paths' => [],
];
