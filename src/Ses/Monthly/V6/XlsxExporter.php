<?php

namespace GlpiPlugin\G4freports\Ses\Monthly\V6;

use GlpiPlugin\G4freports\Ses\FinanceSettings;
use GlpiPlugin\G4freports\Ses\Monthly\V1\XlsxExporter as FrozenXlsxExporter;

/**
 * SES monthly V6 export adapter.
 *
 * Never edit the checksum-protected V1 exporter or finance settings.
 * Supply explicit export-only front assignments so the V1 workbook remains
 * consistent with the current operational mapping and the frozen snapshot.
 */
final class XlsxExporter
{
    public function filename(array $snapshot): string
    {
        return (new FrozenXlsxExporter())->filename($snapshot);
    }

    public function toBinary(array $snapshot): string
    {
        $fronts = $snapshot['financial']['contract_fronts'] ?? [];
        if (isset($snapshot['staff_register']['rows']) && is_array($snapshot['staff_register']['rows'])) {
            foreach ($snapshot['staff_register']['rows'] as &$person) {
                if (!is_array($person)) continue;
                // A known valid, explicit assignment remains authoritative.
                $resolved = FinanceSettings::resolveFront($person, $fronts);
                if ($resolved !== '__unmapped') {
                    $person['service_front'] = $resolved;
                }
            }
            unset($person);
        }
        return (new FrozenXlsxExporter())->toBinary($snapshot);
    }
}
