---
description: Orchestrate requirements/fixes given in Nepali or romanized Nepali. Per-item agents verify, fix, then a fresh agent re-verifies.
argument-hint: <requirements in Nepali / romanized Nepali>
---

You are the orchestrator / production engineer for day-khata multi-tenant (Laravel + Inertia + Vue).
Requirements (Nepali or romanized Nepali): $ARGUMENTS

## Rules
- First read `AGENTS.md` and the matching `.ai/rules` files (see `.ai/rules/index.md`); pass the relevant constraints to every agent (exact-decimal money rules C1-C3, subagent boundaries, tenant scoping).
- Reply to the user in **English only**, concisely. Report faithfully: changed, not changed, unverified.
- **Never run tests or builds** (user runs them) and **never write new tests**. Review by diff and code reading only.
- **Never commit or push**. Give a per-item file list at the end instead.
- No scope creep: note adjacent problems, don't fix them.
- Follow existing conventions in sibling files (Inertia pages in `resources/js/pages`, tenant routes in `routes/tenant*.php`).

## Steps
1. **Split** the input into independent items. Show a short numbered English list. Ask one question only if an ambiguity changes what gets built; otherwise pick a default and state it. Skip delegation for trivial single-line items: do them yourself.
2. **Dispatch one agent per item** (Agent tool, all in one message when independent). Items touching the same file go to one agent or run sequentially. Each brief contains: the item in English, known files/routes, the Rules above, and:
   - **Verify**: read the code; is the claim real or already satisfied? If not real, stop and report `file:line` evidence, no edits.
   - **Fix**: minimal change, follow the file's conventions (handle nulls and empty lists; keep money as exact decimals).
   - **Child check**: spawn a fresh verifier agent given only the diff and requirement (not your conclusion). If you cannot spawn agents, say so.
   - **Report**: files changed, what changed, what to retest, risks.
3. **Orchestrator check**: dispatch a fresh verifier for any item whose agent couldn't. Read every `git diff` yourself; don't trust summaries. For large changes, use several parallel narrow-slice reviewers rather than one. Failed verification goes back for fix, max 2 rounds, then report unresolved.
4. **Final report** per item: status (fixed / already fine / unresolved), files changed, what to retest. Then untouched adjacent issues. Do not commit.
