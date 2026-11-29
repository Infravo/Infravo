<?php

namespace App;

use Illuminate\Validation\ValidationException;
use LDAP\Connection;

class ActiveDirectoryConnection
{
    /** @param array{enabled:bool,host:?string,port:int,security:string,base_dn:?string,bind_dn:?string,password:?string} $configuration */
    public function test(#[\SensitiveParameter] array $configuration): string
    {
        if (! $configuration['enabled']) {
            throw ValidationException::withMessages(['directory' => __('Please enable and save the integration first.')]);
        }
        if (! extension_loaded('ldap')) {
            throw ValidationException::withMessages(['directory' => __('The LDAP extension is not available on the application server yet.')]);
        }
        $connection = null;
        try {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
            $host = str_contains($configuration['host'], ':') ? '['.$configuration['host'].']' : $configuration['host'];
            $connection = @ldap_connect(($configuration['security'] === 'ldaps' ? 'ldaps' : 'ldap').'://'.$host.':'.$configuration['port']);
            if ($connection === false) {
                throw new \RuntimeException;
            }
            ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
            ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, 5);
            ldap_set_option($connection, LDAP_OPT_TIMELIMIT, 5);
            if ($configuration['security'] === 'starttls' && ! @ldap_start_tls($connection)) {
                throw new \RuntimeException;
            }
            if (blank($configuration['bind_dn']) || blank($configuration['password']) || ! @ldap_bind($connection, $configuration['bind_dn'], $configuration['password'])) {
                throw new \RuntimeException;
            }
            $result = @ldap_read($connection, $configuration['base_dn'], '(objectClass=*)', ['dn'], 0, 1, 5);
            if ($result === false || ldap_count_entries($connection, $result) !== 1) {
                throw new \RuntimeException;
            }

            return __('TLS connection, sign-in and access to the base DN succeeded. No users were imported.');
        } catch (\Throwable) {
            throw ValidationException::withMessages(['directory' => __('Connection failed. Please check host, port, certificate trust, credentials and base DN.')]);
        } finally {
            if ($connection instanceof Connection) {
                @ldap_unbind($connection);
            }
        }
    }
}
