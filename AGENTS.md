# Razy · Codex and compatible agents

Read [the shared engineering rules](docs/ENGINEERING.md) in full before project work.
If an instruction file is missing, verify the repository and revision before editing.
Use repository-relative paths in the shared guide. Follow the shared approval limits throughout.
Keep secrets and personal data private. Production deployment needs explicit owner approval each time.

Check the actual PHP API in src/library/Razy/ before proposing a change. Read skills/RAZY-AI-RULES.md and docs/STYLE.md. Keep changes generic and cite the tested source location.

- Start from the requested result. For questions, answer from evidence. For changes, inspect the relevant code and existing tests, implement the scoped change and verify it.
- Use the available tools directly. Preserve unrelated edits. If a command fails, investigate the cause before retrying.
- Report the result, checks actually run and any remaining blocker. Distinguish local evidence, merged code and deployed behaviour.
