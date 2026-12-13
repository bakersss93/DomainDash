<?php

/*
| DEFAULTS ONLY. Barracuda product codes returned by BarracudaONE (GET /v1/product-state): code => [friendly name, verified].
| These seed the table barracuda_product_types (migration) and are the fallback name for a code with no row. Names,
| the on/off switch, categories and billing hints are edited in Settings > BarracudaONE > Products, not here.
*/
return [
    'products' => [
        'EGD' => ['Email Gateway Defense', true],
        'BCAS' => ['Cloud Application Security', false],
        'IP' => ['Impersonation Protection', false],
        'SE' => ['Security Awareness Training', false],
        'IR' => ['Incident Response', false],
        'CCB' => ['Cloud-to-Cloud Backup', false],
        'DI' => ['Data Inspector', false],
        'APWF' => ['Application Protection (WAF)', false],
        'XDR' => ['XDR', true],
        'ENTRA_ID' => ['Entra ID Protection', false],
        'Unknown' => ['Unknown product', true],
    ],

    'categories' => [
        'ApplicationProtection' => 'Application protection',
        'DataProtection' => 'Data protection',
        'EmailProtection' => 'Email protection',
        'NetworkProtection' => 'Network protection',
        'XDR' => 'XDR',
        'Other' => 'Other',
        'ThirdPartyIntegration' => 'Third-party integration',
        'Unknown' => 'Unknown',
    ],

    /* state => [label, badge variant] */
    'states' => [
        'Healthy' => ['Healthy', 'success'],
        'Unhealthy' => ['Unhealthy', 'danger'],
        'NotConfigured' => ['Not configured', 'warning'],
        'NotActivated' => ['Not activated', 'neutral'],
        'ActivationPending' => ['Activation pending', 'info'],
        'ActivationFailed' => ['Activation failed', 'danger'],
        'Unknown' => ['Unknown', 'neutral'],
    ],

    /* States that count as "the client has this product" for billing comparisons. */
    'active_states' => ['Healthy', 'Unhealthy', 'NotConfigured'],
];
