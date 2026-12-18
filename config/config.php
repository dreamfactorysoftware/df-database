<?php

return [
    // Binary fields take base64-encoded content, or an http or https URL whose content is read and stored.
    // The URL host must resolve to public addresses, or be listed in DF_OUTBOUND_ALLOWED_HOSTS.
    'db_binary_url' => [
        // Read URL values for binary fields. Set to false to take base64-encoded content only.
        'fetch'    => env('DF_DB_BINARY_URL_FETCH', true),
        // The largest content read from a URL, in bytes. Default is 16 MB.
        'max_size' => env('DF_DB_BINARY_URL_MAX_SIZE', 16777216),
        // Seconds allowed for each request to a URL.
        'timeout'  => env('DF_DB_BINARY_URL_TIMEOUT', 30),
    ],
    'db_schema'     => [
        // SQL text in table and field definitions ('sql' column definitions, default expressions, type clauses,
        // table options and db_function settings) is accepted from system administrators. Set to false to accept
        // it from any user whose role allows changes to a service's _schema resource.
        'sql_admin_only' => env('DF_DB_SCHEMA_SQL_ADMIN_ONLY', true),
    ],
];
