<?php

namespace App\Dns;

/**
 * Extracts member zones from a catalog zone (RFC 9432).
 */
final class CatalogZoneParser
{
    public const array SUPPORTED_VERSIONS = ['2'];

    /**
     * @param  list<ResourceRecord>  $records  records of the catalog zone
     * @return array<string, string> member zone name => unique member ID
     *
     * @throws ZoneTransferException when the catalog schema version is missing or unsupported
     */
    public function members(string $catalog, array $records): array
    {
        $catalog = strtolower(rtrim(trim($catalog), '.'));
        $versions = [];
        /** @var array<string, list<string>> $ptrs */
        $ptrs = [];
        $suffix = '.zones.'.$catalog;

        foreach ($records as $record) {
            if ($record->type === RecordType::TXT && $record->name === 'version.'.$catalog) {
                $versions[] = implode('', $record->data['strings'] ?? []);
            }

            if ($record->type === RecordType::PTR && str_ends_with($record->name, $suffix)) {
                $id = substr($record->name, 0, -strlen($suffix));

                // Only "<unique-id>.zones.<catalog>" owners define members; deeper names are properties.
                if ($id !== '' && ! str_contains($id, '.') && isset($record->data['target'])) {
                    $ptrs[$id][] = (string) $record->data['target'];
                }
            }
        }

        if (count($versions) !== 1 || ! in_array($versions[0], self::SUPPORTED_VERSIONS, true)) {
            throw new ZoneTransferException(sprintf(
                'Catalog zone [%s] has an unsupported schema version [%s].',
                $catalog,
                implode(', ', $versions) ?: 'none',
            ));
        }

        ksort($ptrs, SORT_STRING);
        $members = [];

        foreach ($ptrs as $id => $targets) {
            // A member node with more than one PTR record is invalid and must be ignored.
            if (count($targets) !== 1) {
                continue;
            }

            $members[$targets[0]] ??= (string) $id;
        }

        ksort($members, SORT_STRING);

        return $members;
    }
}
