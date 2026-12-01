<?php

namespace App\Services;

/**
 * Outcome of a catalog zone synchronisation run.
 */
final class CatalogSyncReport
{
    /** Catalog SOA serial seen on the primary. */
    public ?int $serial = null;

    /** Whether the catalog was transferred and its membership re-applied. */
    public bool $catalogTransferred = false;

    /** Fatal error that prevented reading the catalog. */
    public ?string $error = null;

    /** @var list<string> */
    public array $created = [];

    /** @var list<string> */
    public array $adopted = [];

    /** @var list<string> */
    public array $reactivated = [];

    /** @var list<string> */
    public array $dismissed = [];

    /** @var list<string> */
    public array $updated = [];

    /** @var list<string> */
    public array $unchanged = [];

    /** @var array<string, string> member zone => reason */
    public array $skipped = [];

    /** @var array<string, string> member zone => error */
    public array $failed = [];

    public function successful(): bool
    {
        return $this->error === null && $this->failed === [];
    }
}
