<?php

declare(strict_types=1);

namespace Drupal\joyus_ai_probe\Commands;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the Joyus Drupal AI proof spike.
 */
final class JoyusAiProbeCommands extends DrushCommands {

  private const JOYUS_TAG = 'joyus_probe';

  public function __construct(
    private readonly AiProviderPluginManager $aiProviderManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly UuidInterface $uuid,
  ) {
    parent::__construct();
  }

  /**
   * Probes Drupal AI provider/model resolution, token usage, and logging safety.
   *
   * Defaults to resolve-only mode. Add --execute to burn provider tokens.
   *
   * @command joyus-ai:probe
   * @aliases jaip
   * @option provider Drupal AI provider plugin ID. Defaults to ai.settings default_providers.chat.provider_id.
   * @option model Drupal AI model ID. Defaults to ai.settings default_providers.chat.model_id.
   * @option execute Actually call the provider. Without this, no tokens are burned.
   * @option output Optional path to write the JSON probe result.
   * @usage drush joyus-ai:probe
   *   Resolve configured provider/model and report observability safety without calling a provider.
   * @usage drush joyus-ai:probe --execute --output=/tmp/joyus-ai-probe.json
   *   Call the configured chat provider and write token usage evidence to a JSON file.
   */
  public function probe(array $options = [
    'provider' => NULL,
    'model' => NULL,
    'execute' => FALSE,
    'output' => NULL,
  ]): void {
    $provider_model = $this->resolveProviderModel($options['provider'], $options['model']);
    $trace_id = $this->uuid->generate();
    $tags = [self::JOYUS_TAG, 'joyus_trace:' . $trace_id];

    $result = [
      'schemaVersion' => 'joyus-ai-probe/v1',
      'generatedAt' => gmdate('c'),
      'mode' => $options['execute'] ? 'execute' : 'resolve_only',
      'joyusTraceId' => $trace_id,
      'providerResolution' => $provider_model,
      'budgetAuthorizationCandidate' => $this->buildBudgetAuthorizationCandidate($provider_model),
      'observability' => $this->inspectObservabilitySafety($tags),
      'tokenUsageRecord' => NULL,
      'error' => NULL,
    ];

    if ($provider_model['providerId'] === '' || $provider_model['modelId'] === '') {
      $result['error'] = [
        'kind' => 'provider_model_unconfigured',
        'message' => 'No Drupal AI chat provider/model is configured.',
      ];
      $this->emitResult($result, $options['output']);
      return;
    }

    if ($options['execute'] && !$provider_model['supportedByJoyus']) {
      $result['error'] = [
        'kind' => 'provider_model_unsupported_for_joyus',
        'message' => 'Provider/model was resolved, but Joyus would deny it before token spend.',
      ];
      $this->emitResult($result, $options['output']);
      return;
    }

    try {
      $provider = $this->aiProviderManager->createInstance($provider_model['providerId']);
      $result['providerResolution']['usableForChat'] = $provider->isUsable('chat');
      $result['providerResolution']['configuredModelsCount'] = count($provider->getConfiguredModels('chat'));
    }
    catch (\Throwable $exception) {
      $result['error'] = [
        'kind' => 'provider_resolution_failed',
        'message' => $exception->getMessage(),
      ];
      $this->emitResult($result, $options['output']);
      return;
    }

    if (!$options['execute']) {
      $this->emitResult($result, $options['output']);
      return;
    }

    try {
      $started = microtime(TRUE);
      $input = $this->buildProbeInput($trace_id);
      $output = $provider->chat($input, $provider_model['modelId'], $tags);
      $duration_ms = (int) round((microtime(TRUE) - $started) * 1000);

      $usage = $output->getTokenUsage();
      $input_tokens = $usage->input;
      $output_tokens = $usage->output;
      $cache_read_tokens = $usage->cached;
      $tokens_available = $input_tokens !== NULL || $output_tokens !== NULL || $usage->total !== NULL;

      $result['tokenUsageRecord'] = [
        'joyusTraceId' => $trace_id,
        'tenantId' => 'c2026-local-spike',
        'requestId' => 'joyus-ai-probe-' . $trace_id,
        'attemptNumber' => 1,
        'backend' => 'drupal_ai_candidate',
        'providerMode' => 'byok',
        'usageClass' => 'byok_platform_value',
        'provider' => $provider_model['normalizedProvider'],
        'providerId' => $provider_model['providerId'],
        'generationLayer' => 'drupal_ai',
        'model' => $provider_model['modelId'],
        'authorizedProvider' => $provider_model['providerId'],
        'authorizedModel' => $provider_model['modelId'],
        'inputTokens' => $input_tokens ?? 0,
        'outputTokens' => $output_tokens ?? 0,
        'cacheWriteTokens' => 0,
        'cacheReadTokens' => $cache_read_tokens ?? 0,
        'estimatedCostUsd' => '0.000000',
        'pricingVersion' => 'spike-unpriced',
        'contextPackId' => 'joyus-ai-probe',
        'contextPackVersion' => 'wp1',
        'tokensAvailable' => $tokens_available,
        'redacted' => $result['observability']['promptOutputSafety']['safe'],
        'validationOutcome' => 'accepted',
        'durationMs' => $duration_ms,
      ];
    }
    catch (\Throwable $exception) {
      $this->loggerFactory->get('joyus_ai_probe')->error('Joyus AI probe failed: @message', [
        '@message' => $exception->getMessage(),
      ]);
      $result['error'] = [
        'kind' => 'provider_call_failed',
        'message' => $exception->getMessage(),
      ];
    }

    $this->emitResult($result, $options['output']);
  }

  /**
   * Resolves the provider/model pair before any provider tokens are burned.
   */
  private function resolveProviderModel(?string $provider_id, ?string $model_id): array {
    $default = $this->aiProviderManager->getDefaultProviderForOperationType('chat') ?? [];
    $provider_id = $provider_id ?: ($default['provider_id'] ?? '');
    $model_id = $model_id ?: ($default['model_id'] ?? '');

    return [
      'operationType' => 'chat',
      'providerId' => $provider_id,
      'modelId' => $model_id,
      'normalizedProvider' => $this->normalizeProvider($provider_id),
      'supportedByJoyus' => $this->normalizeProvider($provider_id) !== 'unsupported',
      'fromDefaultConfig' => [
        'providerId' => $default['provider_id'] ?? NULL,
        'modelId' => $default['model_id'] ?? NULL,
      ],
      'usableForChat' => NULL,
      'configuredModelsCount' => NULL,
    ];
  }

  /**
   * Builds the provider/model portion of a Joyus budget authorization request.
   */
  private function buildBudgetAuthorizationCandidate(array $provider_model): array {
    return [
      'tenantId' => 'c2026-local-spike',
      'contextPackId' => 'joyus-ai-probe',
      'workflow' => 'visual_page',
      'sourceRevisionId' => 'probe',
      'sourceHash' => hash('sha256', 'joyus-ai-probe'),
      'providerId' => $provider_model['providerId'],
      'modelId' => $provider_model['modelId'],
      'normalizedProvider' => $provider_model['normalizedProvider'],
      'wouldAuthorizeProviderModel' => $provider_model['supportedByJoyus'],
    ];
  }

  /**
   * Inspects whether Drupal AI Observability can avoid prompt/output retention.
   */
  private function inspectObservabilitySafety(array $tags): array {
    $module_exists = $this->moduleHandler->moduleExists('ai_observability');
    if (!$module_exists) {
      return [
        'moduleInstalled' => FALSE,
        'promptOutputSafety' => [
          'safe' => TRUE,
          'verdict' => 'safe_when_disabled',
          'reason' => 'ai_observability is not installed.',
        ],
      ];
    }

    $config = $this->configFactory->get('ai_observability.settings');
    $logging_enabled = (bool) $config->get('logging_enabled');
    $log_input = (bool) $config->get('log_input');
    $log_output = (bool) $config->get('log_output');
    $log_tags = $this->normalizeLogTags($config->get('log_tags'));
    $log_applies_to_joyus = $logging_enabled && (empty($log_tags) || array_intersect($log_tags, $tags));

    $otel_enabled = (bool) $config->get('otel_enabled');
    $otel_spans = (bool) $config->get('otel_spans');
    $otel_store_input = (bool) $config->get('otel_spans_store_input');
    $otel_store_output = (bool) $config->get('otel_spans_store_output');

    $logs_prompt_or_output = $log_applies_to_joyus && ($log_input || $log_output);
    $otel_prompt_or_output = $otel_enabled && $otel_spans && ($otel_store_input || $otel_store_output);
    $safe = !$logs_prompt_or_output && !$otel_prompt_or_output;
    $safe_reason = 'No active AI Observability setting should persist Joyus-tagged prompt/output bodies.';
    $blocked_reason = 'AI Observability may persist Joyus-tagged prompt/output bodies; '
      . 'block the backend or disable retention.';

    return [
      'moduleInstalled' => TRUE,
      'loggingEnabled' => $logging_enabled,
      'logInput' => $log_input,
      'logOutput' => $log_output,
      'logTags' => $log_tags,
      'logAppliesToJoyusTags' => $log_applies_to_joyus,
      'otelEnabled' => $otel_enabled,
      'otelSpans' => $otel_spans,
      'otelSpansStoreInput' => $otel_store_input,
      'otelSpansStoreOutput' => $otel_store_output,
      'promptOutputSafety' => [
        'safe' => $safe,
        'verdict' => $safe ? 'safe_when_disabled' : 'blocked',
        'reason' => $safe ? $safe_reason : $blocked_reason,
      ],
    ];
  }

  /**
   * Creates a deliberately small prompt for live token usage evidence.
   */
  private function buildProbeInput(string $trace_id): ChatInput {
    $input = new ChatInput([
      new ChatMessage('user', 'Return exactly this compact JSON: {"ok":true,"summary":"joyus probe"}'),
    ]);
    $input->setSystemPrompt(
      'You are responding to a Joyus Drupal AI token-usage probe. Do not include any content from site data.'
    );
    $input->setDebugDataValue('joyus_trace_id', $trace_id);
    $input->setDebugDataValue('joyus_probe', TRUE);
    return $input;
  }

  /**
   * Emits the result to stdout and optionally a file.
   */
  private function emitResult(array $result, ?string $output_path): void {
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === FALSE) {
      throw new \RuntimeException('Failed to encode Joyus AI probe result.');
    }

    if ($output_path) {
      $directory = dirname($output_path);
      if (!is_dir($directory) && !mkdir($directory, 0775, TRUE) && !is_dir($directory)) {
        throw new \RuntimeException(sprintf('Failed to create output directory: %s', $directory));
      }
      file_put_contents($output_path, $json . PHP_EOL);
    }

    $this->output()->writeln($json);
  }

  /**
   * Normalizes Drupal AI provider plugin IDs to Joyus provider families.
   */
  private function normalizeProvider(string $provider_id): string {
    return match (TRUE) {
      str_contains($provider_id, 'anthropic') => 'anthropic',
      str_contains($provider_id, 'openai') => 'openai',
      str_contains($provider_id, 'gemini'), str_contains($provider_id, 'google') => 'gemini',
      default => 'unsupported',
    };
  }

  /**
   * Normalizes AI Observability log tag config.
   */
  private function normalizeLogTags(mixed $value): array {
    if (is_array($value)) {
      return array_values(array_filter(array_map('strval', $value)));
    }
    if (is_string($value) && trim($value) !== '') {
      return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
    return [];
  }

}
