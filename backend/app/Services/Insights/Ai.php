<?php

namespace App\Services\Insights;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\Insights\Connector;

/**
 * Claude (Anthropic, official PHP SDK) for report summaries, photo condition scoring and the AI assistant (drafts of
 * listings, emails and WhatsApps; deal and lead summaries). Switched on by pasting an API key under Insights → Data
 * Sources (connector "claude"); everything works without it.
 *
 * Refusal fallbacks are on ("default"): if the model declines a request for policy reasons, the API retries it on
 * a fallback model inside the same call.
 */
class Ai
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';

    /** Why the last request failed (shown to the user), or null. */
    public ?string $lastError = null;

    public function ready(): bool
    {
        return Connector::for('claude')->ready();
    }

    /**
     * One request. $effort: thinking depth (low for short drafts). Returns the text, or null (with $lastError).
     *
     * @param  array<int, array<string, mixed>>  $content  user content blocks
     */
    private function ask(array $content, int $maxTokens = 4000, ?string $system = null, string $effort = 'low'): ?string
    {
        $this->lastError = null;
        $c = Connector::for('claude');
        if (! $c->ready()) {
            $this->lastError = 'The AI assistant is not switched on. An administrator can add the Claude API key under Insights → Data Sources.';

            return null;
        }
        try {
            $client = new Client(apiKey: (string) $c->cred('api_key'));
            $message = $client->beta->messages->create(
                maxTokens: $maxTokens,
                messages: [['role' => 'user', 'content' => $content]],
                model: $c->cred('model') ?: self::DEFAULT_MODEL,
                system: $system,
                outputConfig: ['effort' => $effort],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            $c->mark('error', 'Claude rejected the API key — check it under Data Sources.');
            $this->lastError = 'The AI assistant’s API key is not valid. Ask an administrator to check it.';

            return null;
        } catch (RateLimitException $e) {
            $this->lastError = 'The AI assistant is busy right now. Try again in a minute.';

            return null;
        } catch (APIStatusException $e) {
            report($e);
            $c->mark('error', 'Claude answered with an error ('.($e->type?->value ?? 'unknown').').');
            $this->lastError = 'The AI assistant could not answer just now. Try again shortly.';

            return null;
        } catch (APIConnectionException $e) {
            $this->lastError = 'Could not reach the AI service. Check the server’s internet connection.';

            return null;
        }
        if ($message->stopReason === 'refusal') {
            $this->lastError = 'The AI assistant declined this request.';

            return null;
        }
        $c->mark('ok', 'Last answer '.now()->format('j M H:i'));
        $text = trim(collect($message->content)->filter(fn ($b) => $b->type === 'text')->map(fn ($b) => $b->text)->implode("\n"));

        return $text !== '' ? $text : null;
    }

    /** A short, factual summary of a report's figures for buyers / sellers (South African English, no invented numbers). */
    public function summary(string $type, array $snapshot): ?string
    {
        $facts = json_encode(array_intersect_key($snapshot, array_flip(['subject', 'stats', 'valuation', 'safety', 'amenities', 'share', 'rates'])), JSON_UNESCAPED_SLASHES);
        $prompt = "You are a South African property analyst writing for an estate agent's client. Using ONLY the figures in this JSON, "
            ."write a 3–5 sentence plain-English summary of this {$type} report: the price level, the trend, how quickly homes sell, "
            .'and anything notable (safety, amenities, yields). Use Rand amounts like R1.85m, no headings, no bullet points, '
            ."and never invent numbers that aren't in the data. If data is thin, say so briefly.\n\n".mb_substr($facts, 0, 12000);

        return $this->ask([['type' => 'text', 'text' => $prompt]]);
    }

    /**
     * Condition & quality score from listing / inspection photos → valuation adjustment (−10% … +10%).
     *
     * @param  array<int, string>  $images  raw JPEG/PNG bytes
     */
    public function condition(array $images): ?array
    {
        if (! $images) {
            return null;
        }
        $content = [];
        foreach (array_slice($images, 0, 6) as $bytes) {
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg', 'data' => base64_encode($bytes)]];
        }
        $content[] = ['type' => 'text', 'text' => 'These photos show one South African residential property. Rate its overall CONDITION (maintenance, wear, damage) '
            .'and QUALITY (finishes, kitchen, bathrooms, fittings) each from 1 (poor) to 5 (excellent), compared with a typical home at its price. '
            .'Reply with only JSON: {"condition":n,"quality":n,"notes":"one short sentence"}'];
        $text = $this->ask($content, 2000, null, 'medium');
        if (! $text || ! preg_match('/\{.*\}/s', $text, $m) || ! ($j = json_decode($m[0], true))) {
            return null;
        }
        $avg = ((float) ($j['condition'] ?? 3) + (float) ($j['quality'] ?? 3)) / 2;

        return ['condition' => (int) ($j['condition'] ?? 3), 'quality' => (int) ($j['quality'] ?? 3), 'notes' => (string) ($j['notes'] ?? ''),
            'adjust' => round(max(-0.1, min(0.1, ($avg - 3) * 0.05)), 3)];
    }

    /** What each assistant task asks for. */
    public const TASKS = [
        'listing_description' => 'Write an engaging property listing description (120–180 words) for South African property portals: lead with the best feature, then rooms, outside areas and location; warm, factual, no exaggeration, no emojis, no ALL CAPS. End with one line inviting a viewing.',
        'listing_social' => 'Write a short social-media post (max 60 words) for this listing, with 2–3 relevant hashtags at the end.',
        'whatsapp' => 'Write a short, friendly WhatsApp message (max 60 words) from the agent to this person, moving things forward with one clear next step. No emojis unless natural, no sign-off line.',
        'email' => 'Write a professional, warm email from the agent to this person (max 150 words) with a subject line first ("Subject: …"), moving things forward with one clear next step.',
        'summary' => 'Summarise where this stands in 3–5 short bullet points, then one line starting "Next best action:" with the single most useful next step for the agent.',
    ];

    /**
     * The AI assistant: draft text for an agent from CRM facts. $instructions are the agent's own extra wishes.
     * Returns null with $lastError when it can't.
     */
    public function draft(string $task, array $facts, ?string $instructions = null, string $agency = '', string $agent = ''): ?string
    {
        $system = 'You help estate agents at '.($agency ?: 'a South African estate agency').' write client communication. '
            .'Use South African English and Rand amounts (R1 850 000 or R1.85m). Use only the facts given — never invent prices, '
            .'sizes, features or promises. If a fact you would need is missing, leave it out rather than guess. '
            .'Reply with the text only — no preamble, no notes to the agent.'.($agent ? ' The agent is '.$agent.'.' : '');
        $prompt = self::TASKS[$task]."\n\nFacts (JSON):\n".mb_substr(json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 12000)
            .($instructions ? "\n\nThe agent also asks: ".mb_substr($instructions, 0, 500) : '');

        return $this->ask([['type' => 'text', 'text' => $prompt]], 4000, $system, $task === 'summary' ? 'medium' : 'low');
    }
}
