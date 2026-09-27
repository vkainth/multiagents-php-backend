<?php

return [

    /*
     * Municipal development-application feeds, one entry per city.
     *
     * Only Coquitlam publishes a machine-readable catalogue today. Port Coquitlam and
     * Port Moody have no open-data portal at all, and Surrey's catalogue endpoints
     * return HTML rather than DCAT. Adding a city later is one entry here plus the
     * field mapping - no code change.
     */
    'developments' => [

        'coquitlam' => [
            'city'   => 'Coquitlam',
            'url'    => 'https://services2.arcgis.com/Q6Lq3evZUGfPrN7o/arcgis/rest/services/Development_Information_Demo/FeatureServer/0/query',
            'portal' => 'https://data.coquitlam.ca/',
            // ArcGIS attribute name => our column
            'map'    => [
                'source_id'    => 'PROJECT_NUMBER',
                'description'  => 'PROJECT_DESCRIPTION',
                'status'       => 'PROJECT_STATUS',
                'applicant'    => 'APPLICANT',
                'address'      => 'ADDRESS',
                'submitted_on' => 'SUBMISSION_DATE',
            ],
            // Declined applications are not news about a neighbourhood.
            'skip_statuses' => ['Declined'],
        ],

    ],
];
