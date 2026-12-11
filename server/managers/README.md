# Managers

One domain per folder: `managers/<Name>/` (PascalCase), namespace `Synth\Managers\<Name>\*`, with its
own `README.md` (contract) and, for architectural work, a `PLAN.md`. Full layout:
[docs/SERVER-FILE-LAYOUT.md](../docs/SERVER-FILE-LAYOUT.md).

## What belongs here

Orchestration, policy and lifecycle for one domain, called from `api/`, `bin/`, `ui/` and `workers/`.
A manager reads and writes data only through `core/entities/system` classes, calls providers only
through `drivers/`, and may call another manager through its public interface. It never calls an
`api/` route, a `ui/` page or a `bin/` script, and contains no SQL.

## Layout

Every manager lives in its own folder, `managers/<Name>/<Name>.php`, in the namespace `Synth\Managers\<Name>`
(for example `Synth\Managers\SessionManager\SessionManager`). There are no flat files or `class_alias` hooks at the
`managers/` root; do not add any.

## Adding a manager

1. Create `managers/<Name>/` with the interface, the implementation and a `README.md` (what it owns,
   public methods, what it refuses).
2. Use `declare(strict_types=1)` and the PSR-4 namespace; no `require_once` for new classes.
3. Add a row to [docs/CHEVO-PARITY.md](../docs/CHEVO-PARITY.md).
