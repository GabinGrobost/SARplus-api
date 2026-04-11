create extension if not exists pgcrypto;

create table if not exists interconnect_events (
  id uuid primary key,
  request_id uuid not null,
  received_at timestamptz not null default now(),
  entity_name text not null,
  departement text not null,
  operation_ref text,
  event_type text,
  envelope_updated_at timestamptz,
  dedupe_key text not null,
  payload_json jsonb not null
);

create unique index if not exists ux_interconnect_events_dedupe_key
  on interconnect_events(dedupe_key);

create index if not exists ix_interconnect_events_entity_ref
  on interconnect_events(entity_name, departement, operation_ref);

create table if not exists active_operations (
  entity_name text not null,
  departement text not null,
  operation_ref text not null,
  operation_name text,
  operation_type text,
  status text not null check (status in ('active', 'closed')),
  operation_json jsonb,
  last_snapshot_json jsonb,
  first_seen_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  primary key(entity_name, departement, operation_ref)
);

create index if not exists ix_active_operations_status_updated
  on active_operations(status, updated_at desc);
