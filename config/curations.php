<?php

return [
    'statuses' => [
        'uploaded' => 1,
        'precuration' => 2,
        'disease-entity-assigned' => 3,
        'in-progress' => 4,
        'curation-in-progress' => 4, // must come second for BulkCurationProcessor
        'precuration-complete' => 4, // must come second for BulkCurationProcessor
        'provisional' => 5,
        'curation-provisional' => 5, // must come second for BulkCurationProcessor
        'approved' => 6,
        'curation-approved' => 6, // must come second for BulkCurationProcessor
        'recuration-assigned' => 7,
        'retired-assignment' => 8,
        'published' => 9,
        'unpublished-on-gci' => 10,
    ],
    'classifications' => [
        'definitive' => 1,
        'strong' => 2,
        'moderate' => 3,
        'limited' => 4,
        'no-known-disease-relationship' => 5,
        'disputed' => 6,
        'refuted' => 7,
    ],
];
