# SYNTH protocol schemas

The only protocol source of truth is the repository root `protocol/v1`, documented in
[`../../../protocol/README.md`](../../../protocol/README.md).
Client and server share that one tree. From `client/`, run `python scripts/verify_protocol.py`.

The former Dialectic-era schema copies were removed because they described a competing
envelope and could drift from the strict `synth.*.v1` JSON and NDJSON contracts.
