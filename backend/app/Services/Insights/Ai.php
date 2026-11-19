<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use Illuminate\Support\Facades\Http;

/**
 * Claude (Anthropic) for plain-language report summaries and photo condition scoring. Switched on by pasting an API key
 * under Insights → Data Sources; everything works without it (summaries fall back to a template).
 */
class Ai
{
    public function ready(): bool
    {
        return Connector::for('claude')->ready();
    }

    private function ask(array $content, int $maxTokens = 700): ?string
    {
        $c = Connector::for('claude');
        if (! $c->ready()) {
            return null;
        }
        $res = rescue(fn () => Http::withHeaders(['x-api-key' => $c->cred('api_key'), 'anthropic-version' => '2023-06-01'])->timeout(60)
            ->post('https://api.anthropic.com/v1/messages', ['model' => $c->cred('model') ?: 'claude-sonnet-5-5', 'max_tokens' => $maxTokens,
                'messages' => [['role' => 'user', 'content' => $content]]])->throw()->json(), null, report: false);
        if (! $res) {
            $c->mark('error', 'Claude did not answer — check the API key and model.');

            return null;
        }
        $c->mark('ok', 'Last summary written '.now()->format('j M H:i'));

        return trim(collect($res['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n"));
    }

    /** A short, factual summary of a report's figures for buyers / sellers (South African English, no invented numbers). */
    public function summary(string $type, array $snapshot): ?string
    {
        $facts = json_encode(array_intersect_key($snapshot, array_flip(['subject', 'stats', 'valuation', 'safety', 'amenities', 'share', 'rates'])), JSON_UNESCAPED_SLASHES);
        $prompt = "You are a South African property analyst writing for an estate agent's client. Using ONLY the figures in this JSON, "
            ."write a 3–5 sentence plain-English summary of this {$type} report: the price level, the trend, how quickly homes sell, "
            .'and anything notable (safety, amenities, yields). Use Rand amounts like R1.85m, no headings, no bullet points, '
            ."and never invent numbers that aren't in the data. If data is thin, say so briefly.\n\n".mb_substr($facts, 0, 12000);

        return $this->ask([['type' => 'text', 'text' => $prompt]], 400);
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
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg', 'data' => base64_encode($bytes)]];
        }
        $content[] = ['type' => 'text', 'text' => 'These photos show one South African residential property. Rate its overall CONDITION (maintenance, wear, damage) '
            .'and QUALITY (finishes, kitchen, bathrooms, fittings) each from 1 (poor) to 5 (excellent), compared with a typical home at its price. '
            .'Reply with only JSON: {"condition":n,"quality":n,"notes":"one short sentence"}'];
        $text = $this->ask($content, 200);
        if (! $text || ! preg_match('/\{.*\}/s', $text, $m) || ! ($j = json_decode($m[0], true))) {
            return null;
        }
        $avg = ((float) ($j['condition'] ?? 3) + (float) ($j['quality'] ?? 3)) / 2;

        return ['condition' => (int) ($j['condition'] ?? 3), 'quality' => (int) ($j['quality'] ?? 3), 'notes' => (string) ($j['notes'] ?? ''),
            'adjust' => round(max(-0.1, min(0.1, ($avg - 3) * 0.05)), 3)];
    }
}
