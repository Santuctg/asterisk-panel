# Per-tenant Asterisk instances (same server)

Date: 2026-12-08
Status: proposed - awaiting approval

## Intent

Strict SIP isolation between tenants. Today one Asterisk instance serves every
tenant: the 5060 listener accepts any valid extension credentials regardless of
the tenant's configured port, because PJSIP matches inbound requests by
username/auth, not by transport. Giving each tenant its own Asterisk process
removes that shared listener entirely.

## Goals

- Every enabled tenant talks to its own Asterisk instance: own config
  directory, AMI listener, SIP transports, RTP range and HTTP/WebSocket port.
- Tenant A's credentials cannot register on tenant B's listeners.
- Panel behavior stays the same for users; the legacy instance keeps serving
  its tenant untouched.
- The instance record keeps a host field so a future phase can move an
  instance to another server without a schema change.

## Non-goals

- Remote Asterisk servers in this phase (the AMI host field prepares it).
- Different Asterisk versions per tenant.
- Changing the web layer's tenant/vhost model.

## Constraints

- Asterisk supports multiple processes via `asterisk -C <asterisk.conf>`; each
  instance needs its own `astspooldir`, `astlogdir`, `astdbdir`, run dir, pid
  file and control socket, plus distinct AMI, HTTP and RTP ports.
- The Ubuntu package ships one `asterisk.service`; a new
  `asterisk@.service` template unit runs one instance per tenant context.
- Memory: roughly 100 MB per Asterisk instance.
- The panel currently resolves AMI and config paths from static env config
  (`AmiClient`, `ConfigGenerator`); this must become per-tenant with a legacy
  fallback.
- Custom SIP ports must stay open in the firewall.

## Approaches

1. **Same server, multiple instances** (chosen): cheap, one box, isolation at
   the process/listener level.
2. **Separate server per tenant**: strongest isolation and scales, but needs
   remote deployment, per-instance credentials and network work. Deferred.
3. **Per-tenant ports on one instance**: already shipped; cannot isolate
   inbound traffic, so it does not meet the goal.

## What is decided (proposal - correct anything wrong)

- New table `asterisk_instances`, one row per tenant: `tenant_id`, `config_dir`,
  `ami_host`, `ami_port`, `ami_user`, `ami_secret`, `http_port`,
  `rtp_start`, `rtp_end`, `enabled`. SIP ports stay on `tenants`.
- The tenant currently served by the legacy instance keeps it (AMI 5038,
  current SIP ports, `/etc/asterisk/asterisk_panel`). Other tenants get an
  instance row with auto-derived, collision-free ports (overridable in the
  tenant dialog) on creation of the row.
- `AsteriskInstance` service resolves the instance for a tenant; `AmiClient`
  and `AsteriskManager` accept an instance; `ConfigGenerator` writes into the
  tenant's instance config directory.
- Config root per tenant: `/etc/asterisk/tenants/<context>/` with its own
  `asterisk.conf`, `pjsip.conf`, `extensions.conf`, `voicemail.conf`, etc.
- `asterisk@<context>.service` template unit; apply-config and reload actions
  target the tenant's instance.
- Web Phone / live-listen WebSocket vhost per tenant proxies to that
  instance's HTTP port.
- CDR import loops over instances (each writes its own Master.csv); recording
  filenames already carry the tenant context, so the shared recording
  directory can stay in this phase.

## Phases

1. Instance model and resolution: DB table + migration, `AsteriskInstance`
   service, per-tenant AMI client and config-dir resolution with legacy
   fallback. Tests cover resolution and fallback.
2. Instance provisioning: directories, `asterisk.conf`, systemd template,
   port allocation, `Apply config` per instance.
3. Routing per instance: HTTP/WS, CDR import, recordings, live listen.
4. Migration of existing tenants to their own instances and operator docs.

## What is left to the builder

- Exact default port formula per instance (must avoid RTP 10000-20000 and the
  AMI/HTTP defaults).
- Which UI surfaces show per-instance settings (tenant dialog vs Settings).
- How the legacy tenant is chosen during migration.
