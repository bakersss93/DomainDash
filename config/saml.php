<?php

return [
    /* Allowed clock skew in seconds applied on top of the library's own checks (library constant is 180s). */
    'clock_skew' => 60,

    /* Pending AuthnRequest lifetime (seconds). The IdP round-trip must complete inside this. */
    'request_ttl' => 600,

    /* Metadata fetch timeout (seconds). */
    'metadata_timeout' => 10,

    /* Claim names (Microsoft Entra ID defaults). */
    'claims' => [
        'object_id' => 'http://schemas.microsoft.com/identity/claims/objectidentifier',
        'tenant_id' => 'http://schemas.microsoft.com/identity/claims/tenantid',
        'email' => ['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress', 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/upn', 'email'],
        'name' => ['http://schemas.microsoft.com/identity/claims/displayname', 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name'],
        'groups' => 'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups',
        // "Emit groups as role claims" in Entra sends the same group values in the role claim instead.
        'roles' => 'http://schemas.microsoft.com/ws/2008/06/identity/claims/role',
        'groups_overage' => ['http://schemas.microsoft.com/claims/groups.link'],
    ],
];
