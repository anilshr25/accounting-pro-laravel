# accounting/backend

## Required checks for every code change

Before editing, complete steps 1–5 and briefly state the evidence and intended file placement.

1. Inspect the project tree, Git status, scoped instructions, entry points, adjacent implementation and tests for the affected feature.
2. Confirm framework and tool versions from installed packages and lockfiles. Flag missing evidence or conflicting manifests.
3. Use `project-stack-discovery` and read the relevant installed SKILL.md files for the task and versions. If a skill is unavailable, report the gap and follow documented project conventions.
4. Locate reusable components, services, utilities and test fixtures. Check callers and shared contracts before introducing new abstractions.
5. Compare proposed paths, naming and dependency direction with sibling features and architecture guidelines. Resolve conflicts before coding.

After editing, complete step 6 before reporting completion.

6. Add regression coverage for changed behavior. Run applicable tests, lint, type checks and builds. Review the final diff and file placement, then report results and any checks left unverified.

## AI workflow for accounting/backend

Declared stack includes Laravel 12, Tailwind CSS 4, Vite 7. Confirm versions locally. Apply only guidance for the current stack if older examples differ.

- Start with the relevant files in `README.md`, `app`, `routes`, `resources/js`, `tests`.
- Follow global AI rules and scoped instructions. Inspect local changes and tests first. Preserve existing work and public contracts.
- Select relevant installed skills from `project-stack-discovery`, `laravel-architecture`, `laravel-validation`, `laravel-api-contracts`, `frontend-design-review`. Read each selected SKILL.md and follow project overrides.
- Trace routes through middleware and Form Requests. Enforce authorization server-side. Keep controllers thin, business logic in services and database queries and Eloquent in repositories. Use transactions for multi-step writes. Paginate collections and serialize through Resources where supported. Preserve legacy response contracts.
- Check changed screens in a browser at mobile and desktop sizes, including keyboard navigation and supported themes.
- Use the project package manager to run with applicable package.json scripts `build`. Inspect scripts for auto-fixes before running.
- Relevant checks include `vendor/bin/phpunit`, `vendor/bin/pint --dirty`. Use isolated test data and review formatter changes.
- Protect secrets and private data. Get explicit approval for destructive actions, deployment or production changes.
- Add regression coverage for behavior changes. Run applicable tests, lint, type checks and builds. Review the diff and report failures and unverified work.
