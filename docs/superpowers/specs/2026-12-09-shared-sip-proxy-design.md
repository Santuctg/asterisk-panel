# Shared SIP port via Kamailio (phones only)

Date: 2026-12-09
Status: proposed

## Intent

Today every tenant has its own Asterisk instance and therefore its own SIP
port. The user wants all tenant **phones** to register on one public port
(typically UDP 5060) while keeping a separate Asterisk process per tenant.
Trunks keep their current direct registration to providers.

## Goals

- One public UDP SIP listener (5060) for all tenant phones.
- Kamailio forwards REGISTER (and in-dialog SIP) to the correct tenant
  Asterisk instance based on the tenant's SIP realm/domain.
- Each tenant keeps its own Asterisk instance, dialplan context, credentials
  and isolation; the proxy never terminates authentication.
- The panel no longer needs to hand out a per-tenant port for phones:
  provisioning points all phones at the proxy port.

## Non-goals

- Routing trunk traffic through Kamailio (trunks register directly from their
  instance).
- TLS/WSS termination at Kamailio in this phase (UDP only; existing TLS
  listener on the instance stays for direct use).
- Kamailio HA/clustering.

## Constraints

- Kamailio is available from Ubuntu apt (`kamailio`).
- Each tenant has a unique `tenants.domain` (SIP realm) in normal installs;
  tenants without a domain must be excluded from proxy routing.
- Tenant instances listen on loopback-only transports for proxy traffic, or
  on their distinct ports with a firewall allowing only the proxy host.
- Asterisk must accept `From`/`Request-URI` domains rewritten by the proxy;
  the panel's generated PJSIP endpoints already qualify as `ext@realm`.
- RTP stays end-to-end between phones and the tenant Asterisk - Kamailio only
  proxies signalling.

## Approach

- Install Kamailio and a generated `kamailio.cfg`:
  - listen `udp:0.0.0.0:5060`
  - route REGISTER by `domain` in To/From to `127.0.0.1:<tenant ami/ port mapping>`,
    sourced from the panel database via a generated route file
  - in-dialog requests use the `Path`/contact binding recorded at registration
    (stateful proxy with `usrloc` in memory is acceptable for phase 1)
  - fail closed (403/404) for unknown domains.
- New panel service `SipProxyManager` generates the routing file from
  `tenants.domain` + `asterisk_instances` and reloads Kamailio via a
  narrowly scoped sudo helper (same pattern as SSL/update helpers).
- `AsteriskInstance::ensureForTenant` assigns an internal SIP port used only
  by the proxy; the panel's provisioning `SIP_PORT` becomes the proxy port
  for proxied tenants.
- Apply-config regenerates the Kamailio routes along with Asterisk configs.
- Fail2ban/CDR/AMI are unaffected.

## Risks

- NAT: phones behind NAT will have their Contact rewritten; Kamailio's
  `usrloc` must preserve it. Test with at least one real phone.
- Multi-tenant setups where two tenants share a domain cannot be routed by
  realm; they would need a username-prefix rule (deferred).
- Kamailio adds a new single point of failure for phone registration.

## Left to the builder

- Exact kamailio.cfg script and the sudoers rule for reload.
- Whether to keep the direct ports reachable from phones as a fallback.
