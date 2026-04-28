# Joyus AI WP1 Provider, Token, And Observability Probe

This is a spike-only harness for the Joyus Drupal AI dual-backend plan.

It proves four things before Joyus commits to a Drupal AI integration:

- Drupal can resolve the configured AI provider/model before a provider call.
- A Joyus-style budget authorization request can include that exact provider/model pair.
- Drupal AI `ChatOutput::getTokenUsage()` can produce token evidence for cost comparison.
- AI Observability is safe only when prompt/output retention is disabled or a future
  per-call filter is proven before persistence.

## GitHub Target

This work is intended to run against the Zivtech fork:

`https://github.com/zivtech/c2026`

Branch:

`codex/joyus-drupal-ai-wp1-spike`

## Probe Module

Module path:

`web/modules/custom/joyus_ai_probe`

The module is not part of the normal FinDrop recipe. Enable it only for the spike.

```sh
ddev drush en joyus_ai_probe -y
```

Resolve provider/model and inspect Observability safety without burning tokens:

```sh
ddev drush joyus-ai:probe
```

Call the configured chat provider and write token evidence:

```sh
ddev drush joyus-ai:probe --execute --output=docs/joyus-ai-wp1/evidence/anthropic-default.json
```

Override provider/model:

```sh
ddev drush joyus-ai:probe --provider=anthropic --model=claude-sonnet-4-6 --execute
ddev drush joyus-ai:probe --provider=openai --model=gpt-4o-mini --execute
```

Gemini is part of the Joyus comparison target, but this `c2026` lockfile
currently includes Anthropic, OpenAI, and amazee.io providers, not a Gemini
provider. The spike should record Gemini as unavailable here unless a Gemini
provider is added intentionally.

## Expected JSON Evidence

The command emits:

- `providerResolution`: provider/model chosen before any provider call.
- `budgetAuthorizationCandidate`: the provider/model portion of the Joyus
  authorization request that would happen before token spend.
- `observability.promptOutputSafety`: `safe_when_disabled` or `blocked`.
- `tokenUsageRecord`: Joyus-shaped token evidence when `--execute` is used.

The generated `tokenUsageRecord` deliberately uses:

- `backend: drupal_ai_candidate`
- `providerMode: byok`
- `usageClass: byok_platform_value`
- `generationLayer: drupal_ai`
- `pricingVersion: spike-unpriced`

Pricing should be applied later by Joyus using the model and pricing version from the dual-backend plan.

## Observability Safety Rule

The spike treats Drupal AI candidate generation as blocked when either of these is true for Joyus-tagged calls:

- AI Observability logging stores input or output.
- OpenTelemetry spans store input or output.

Token metadata is acceptable. Prompt/output bodies are not.

## Cost Comparison Procedure

Run the same source fixture through:

1. Joyus-managed generation.
2. Drupal-AI-routed generation with this probe.

For each run, record:

- provider family
- provider plugin id
- model id
- input tokens
- output tokens
- cached tokens
- estimated cost
- billing mode (`platform_managed_provider` or `byok_platform_value`)
- validation outcome
- observability safety verdict

Use those records to populate the Joyus dual-backend cost comparison report.
