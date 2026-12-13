<?php

return [
    'series_requested' => [
        'label' => 'Lead magnet: mail series may start',
        'description' => 'Fires once after the delivery mail of a file or link resource that names a mail series, when the series is switched on and has never run for the address. The delivery mail itself is unchanged.',
        'resource' => 'Resource handle',
        'resource_help' => 'The handle of the lead magnet resource, for example "leitfaden".',
    ],
];
