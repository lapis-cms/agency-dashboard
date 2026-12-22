<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard\Migrations;

use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IndexStatement;
use Tempest\Database\QueryStatements\UniqueStatement;

/**
 * Monitored sites and their health-check history. Portable across SQLite,
 * MySQL and PostgreSQL: unique constraints and indexes are separate statements
 * inside CompoundStatement so Tempest never drops them.
 */
final class CreateAgencyTables implements MigratesUp
{
    /** Tempest's migration name. */
    public string $name = '2026_12_22_lapis_agency_tables';

    /** Creates `agency_sites` and `agency_checks` with their constraints and indexes. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('agency_sites')
                ->primary('id')
                ->varchar('slug', 80)
                ->varchar('name', 160)
                ->varchar('url', 255)
                ->text('api_key', nullable: true)
                ->varchar('last_status', 20, default: 'unknown')
                ->integer('last_latency_ms', nullable: true)
                ->varchar('lapis_version', 40, nullable: true)
                ->varchar('php_version', 40, nullable: true)
                ->varchar('last_backup_at', 40, nullable: true)
                ->integer('doctor_issues', default: 0)
                ->text('last_error', nullable: true)
                ->varchar('last_checked_at', 32, nullable: true)
                ->varchar('created_at', 32),
            new UniqueStatement('agency_sites', ['slug']),
            new CreateTableStatement('agency_checks')
                ->primary('id')
                ->integer('site_id')
                ->varchar('status', 20)
                ->integer('http_status', default: 0)
                ->integer('latency_ms', default: 0)
                ->text('summary', nullable: true)
                ->varchar('checked_at', 32),
            new IndexStatement('agency_checks', ['site_id', 'checked_at']),
        );
    }
}
