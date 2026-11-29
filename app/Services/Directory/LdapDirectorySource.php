<?php

namespace App\Services\Directory;

use Illuminate\Validation\ValidationException;
use LDAP\Connection;
use RuntimeException;

/** Reads user accounts page by page via LDAP from Active Directory. The directory is never changed. */
class LdapDirectorySource implements DirectorySource
{
    private const int PAGE_SIZE = 500;

    /** @param array{enabled:bool,host:?string,port:int,security:string,base_dn:?string,bind_dn:?string,password:?string} $configuration */
    public function __construct(#[\SensitiveParameter] private array $configuration, private string $filter) {}

    public function users(): iterable
    {
        if (! $this->configuration['enabled'] || blank($this->configuration['host']) || blank($this->configuration['base_dn'])) {
            throw ValidationException::withMessages(['directory' => __('The Active Directory connection is not fully configured.')]);
        }
        if (! extension_loaded('ldap')) {
            throw ValidationException::withMessages(['directory' => __('The LDAP extension is not available on the application server.')]);
        }
        $connection = $this->connect();
        try {
            $cookie = '';
            do {
                $result = @ldap_search($connection, (string) $this->configuration['base_dn'], $this->filter, LdapEntry::ATTRIBUTES, 0, 0, 30, LDAP_DEREF_NEVER, [
                    ['oid' => LDAP_CONTROL_PAGEDRESULTS, 'iscritical' => true, 'value' => ['size' => self::PAGE_SIZE, 'cookie' => $cookie]],
                ]);
                if ($result === false) {
                    throw new RuntimeException(__('The LDAP search failed: :error', ['error' => ldap_error($connection)]));
                }
                $errorCode = 0;
                $controls = [];
                ldap_parse_result($connection, $result, $errorCode, $matchedDn, $errorMessage, $referrals, $controls);
                if ($errorCode !== 0) {
                    throw new RuntimeException(__('The directory rejected the search (code :code).', ['code' => $errorCode]));
                }
                foreach ((array) ldap_get_entries($connection, $result) as $key => $entry) {
                    if (is_int($key) && is_array($entry) && ($user = LdapEntry::normalize($entry)) !== null) {
                        yield $user;
                    }
                }
                $cookie = (string) ($controls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '');
                ldap_free_result($result);
            } while ($cookie !== '');
        } finally {
            @ldap_unbind($connection);
        }
    }

    private function connect(): Connection
    {
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        $host = str_contains((string) $this->configuration['host'], ':') ? '['.$this->configuration['host'].']' : $this->configuration['host'];
        $connection = @ldap_connect(($this->configuration['security'] === 'ldaps' ? 'ldaps' : 'ldap').'://'.$host.':'.$this->configuration['port']);
        if ($connection === false) {
            throw new RuntimeException(__('Could not connect to the domain controller.'));
        }
        ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, 10);
        if ($this->configuration['security'] === 'starttls' && ! @ldap_start_tls($connection)) {
            throw new RuntimeException(__('StartTLS with the domain controller failed.'));
        }
        if (blank($this->configuration['bind_dn']) || blank($this->configuration['password']) || ! @ldap_bind($connection, (string) $this->configuration['bind_dn'], (string) $this->configuration['password'])) {
            throw new RuntimeException(__('The directory rejected the sign-in.'));
        }

        return $connection;
    }
}
