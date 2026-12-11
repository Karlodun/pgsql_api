<?php
// Services exposed by this pgsql_api installation.
//
// A service is a native libpq service name. Every connection parameter (host,
// port, dbname, sslmode, ...) lives in the PostgreSQL client configuration —
// a file named by PGSERVICEFILE, ~/.pg_service.conf, or the system-wide
// pg_service.conf — and is managed by the administrator. pgsql_api never
// locates, reads, parses or writes service files: this file only decides which
// service names may be used and how they are presented to clients.
//
// Clients may additionally send `user` and `password`; explicit values
// override what the service definition contains (per-user PostgreSQL
// authentication). Every other connection parameter is rejected.
//
// https://www.postgresql.org/docs/current/libpq-pgservice.html

$pgsql_services = [
    'dev_local' => [
        'name' => 'dev_local',
        'class' => 'dev',
        'description' => 'Localhost development database (libpq service: dev_local)',
    ],
    'dev_socket' => [
        'name' => 'dev_socket',
        'class' => 'dev',
        'description' => 'Development database via Unix socket (libpq service: dev_socket)',
    ],
];
