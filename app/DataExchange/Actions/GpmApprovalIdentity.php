<?php

namespace App\DataExchange\Actions;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Illuminate\Support\Facades\Validator;

class GpmApprovalIdentity
{
    public function handle(array $payload): array
    {
        $validator = Validator::make($payload, [
            'schema_version' => ['required', 'in:2.0.2'],
            'data.group.uuid' => ['required', 'uuid'],
            'data.group.affiliation_id' => ['required', 'regex:/^[0-9]+$/'],
            'data.group.type' => ['required', 'in:gcep'],
            'data.date_approved' => ['required', 'string'],
            'data.scope.genes' => ['present', 'array'],
            'data.scope.genes.*.hgnc_id' => ['required'],
            'data.scope.genes.*.gene_symbol' => ['required', 'string'],
        ]);
        if ($validator->fails()) {
            // Field names only: do not copy member or other payload values into logs.
            throw new InvalidArgumentException('Invalid approval fields: '.implode(', ', array_keys($validator->errors()->toArray())));
        }
        $date = $payload['data']['date_approved'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $date)) {
            throw new InvalidArgumentException('Approval timestamp must include an explicit timezone.');
        }
        try {
            $approved = new DateTimeImmutable($date);
        } catch (\Exception $e) {
            throw new InvalidArgumentException('Invalid approval timestamp.');
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid approval timestamp.');
        }
        $genes = $payload['data']['scope']['genes'];
        if (!array_is_list($genes)) {
            throw new InvalidArgumentException('Approved genes must be a list.');
        }
        $ids = [];
        foreach ($genes as $gene) {
            $id = $gene['hgnc_id'];
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^(?:HGNC:)?([0-9]{1,18})$/iD', (string) $id, $match)) {
                throw new InvalidArgumentException('Invalid HGNC identifier.');
            }
            $id = ltrim($match[1], '0');
            if ($id === '') {
                throw new InvalidArgumentException('HGNC identifiers must be positive.');
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        $logical = [
            'gcep_final_approval',
            strtolower($payload['data']['group']['uuid']),
            $approved->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
        ];
        $key = hash('sha256', json_encode($logical, JSON_THROW_ON_ERROR));
        $fingerprint = hash('sha256', json_encode([
            $logical, ltrim((string) $payload['data']['group']['affiliation_id'], '0'), $ids,
        ], JSON_THROW_ON_ERROR));

        return ['key' => $key, 'fingerprint' => $fingerprint];
    }
}
