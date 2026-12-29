<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AiListingController extends Controller
{
    private const ALLOWED_CONDITIONS = ['new', 'like_new', 'good', 'used'];

    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'notes' => ['required', 'string', 'min:4', 'max:500'],
        ]);

        $notes = trim($data['notes']);
        $categories = Category::query()->select(['id', 'name'])->orderBy('name')->get();
        $prompt = $this->buildPrompt($notes, $categories);

        $provider = Str::lower((string) config('services.ai.provider', 'auto'));
        $order = match ($provider) {
            'groq' => ['groq'],
            'gemini' => ['gemini'],
            'openai' => ['openai'],
            'mock' => [],
            default => ['groq', 'gemini', 'openai'],
        };

        foreach ($order as $candidate) {
            $result = match ($candidate) {
                'groq' => $this->callOpenAiCompatible(
                    'groq',
                    'https://api.groq.com/openai/v1/chat/completions',
                    (string) config('services.groq.key', ''),
                    (string) config('services.groq.model', 'llama-3.3-70b-versatile'),
                    $prompt,
                    $notes,
                    $categories
                ),
                'openai' => $this->callOpenAiCompatible(
                    'openai',
                    'https://api.openai.com/v1/chat/completions',
                    (string) config('services.openai.key', ''),
                    (string) config('services.openai.model', 'gpt-4o-mini'),
                    $prompt,
                    $notes,
                    $categories
                ),
                'gemini' => $this->callGemini($prompt, $notes, $categories),
                default => null,
            };

            if ($result !== null) {
                return response()->json([
                    ...$result,
                    'source' => $candidate,
                ]);
            }
        }

        return response()->json([
            ...$this->buildFallback($notes, $categories),
            'source' => 'fallback',
        ]);
    }

    /**
     * @param  Collection<int, Category>  $categories
     */
    private function buildPrompt(string $notes, Collection $categories): string
    {
        $catList = $categories->map(fn (Category $c) => "{$c->id}: {$c->name}")->implode(', ');

        return implode("\n", [
            "Tu es un assistant e-commerce pour Soukna, une marketplace locale au Tchad (vente de produits neufs et d'occasion).",
            "A partir des notes courtes d'un vendeur, genere une annonce claire, honnete, professionnelle et en francais.",
            "Reponds UNIQUEMENT avec un objet JSON valide sans markdown, avec exactement ces cles :",
            '{"title":"...","description":"...","category_id":null,"condition":"new"}',
            "Regles :",
            "- title : max 75 caracteres, clair et vendeur, sans emojis.",
            "- description : 2 a 4 phrases courtes + mention que la livraison/remise se convient par chat avec le vendeur. N'invente pas de garantie ou de caracteristique absente des notes.",
            "- condition : exactement une valeur parmi new, like_new, good, used.",
            "- category_id : un entier parmi la liste suivante si pertinent, sinon null : [{$catList}].",
            "Notes du vendeur : \"{$notes}\"",
        ]);
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>|null
     */
    private function callOpenAiCompatible(
        string $provider,
        string $endpoint,
        string $apiKey,
        string $model,
        string $prompt,
        string $notes,
        Collection $categories
    ): ?array {
        if ($apiKey === '') {
            return null;
        }

        try {
            $response = Http::timeout(15)
                ->withToken($apiKey)
                ->post($endpoint, [
                    'model' => $model,
                    'temperature' => 0.4,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => 'Tu reponds uniquement en JSON valide.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning("AI generate-listing failed ({$provider})", ['status' => $response->status()]);
                return null;
            }

            $text = (string) data_get($response->json(), 'choices.0.message.content', '');
            return $this->normalizeAiJson($text, $notes, $categories);
        } catch (\Throwable $e) {
            Log::warning("AI generate-listing exception ({$provider})", ['message' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>|null
     */
    private function callGemini(string $prompt, string $notes, Collection $categories): ?array
    {
        $apiKey = (string) config('services.gemini.key', '');
        if ($apiKey === '') {
            return null;
        }

        $model = (string) config('services.gemini.model', 'gemini-2.0-flash');

        try {
            $response = Http::timeout(15)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                [
                    'contents' => [
                        ['parts' => [['text' => $prompt]]],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.4,
                        'responseMimeType' => 'application/json',
                    ],
                ]
            );

            if (! $response->successful()) {
                Log::warning('AI generate-listing failed (gemini)', ['status' => $response->status()]);
                return null;
            }

            $text = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
            return $this->normalizeAiJson($text, $notes, $categories);
        } catch (\Throwable $e) {
            Log::warning('AI generate-listing exception (gemini)', ['message' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>|null
     */
    private function normalizeAiJson(string $text, string $notes, Collection $categories): ?array
    {
        $decoded = json_decode(trim($text), true);
        if (! is_array($decoded) || empty($decoded['title']) || empty($decoded['description'])) {
            return null;
        }

        $validCatIds = $categories->pluck('id')->all();
        $catId = isset($decoded['category_id']) ? (int) $decoded['category_id'] : null;
        if (! in_array($catId, $validCatIds, true)) {
            $catId = $this->guessCategoryId($notes, $categories);
        }

        $condition = (string) ($decoded['condition'] ?? 'new');
        if (! in_array($condition, self::ALLOWED_CONDITIONS, true)) {
            $condition = $this->guessCondition($notes);
        }

        return [
            'title' => Str::limit(trim((string) $decoded['title']), 120, ''),
            'description' => trim((string) $decoded['description']),
            'category_id' => $catId,
            'condition' => $condition,
        ];
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>
     */
    private function buildFallback(string $notes, Collection $categories): array
    {
        $clean = preg_replace('/\s+/', ' ', $notes) ?? $notes;
        $title = Str::limit(Str::ucfirst($clean), 75, '');
        $condition = $this->guessCondition($clean);

        $conditionLabel = match ($condition) {
            'like_new' => 'Comme neuf',
            'good' => 'Bon état',
            'used' => 'Occasion',
            default => 'Neuf',
        };

        $description = implode("\n\n", [
            "{$clean}.",
            "État déclaré : {$conditionLabel}.",
            "Intéressé(e) ? Écrivez directement via le chat Soukna pour poser vos questions et convenir du lieu de remise ou de livraison (paiement en espèces, Airtel Money ou Moov Money).",
        ]);

        return [
            'title' => $title,
            'description' => $description,
            'category_id' => $this->guessCategoryId($clean, $categories),
            'condition' => $condition,
        ];
    }

    private function guessCondition(string $text): string
    {
        $lower = Str::lower($text);
        if (Str::contains($lower, ['comme neuf', 'quasi neuf', 'presque neuf'])) {
            return 'like_new';
        }
        if (Str::contains($lower, ['bon etat', 'bon état', 'propre', 'bien entretenu'])) {
            return 'good';
        }
        if (Str::contains($lower, ['occasion', 'utilise', 'utilisé', 'usé', 'deuxieme main', 'deuxième main', 'seconde main'])) {
            return 'used';
        }
        return 'new';
    }

    /**
     * @param  Collection<int, Category>  $categories
     */
    private function guessCategoryId(string $text, Collection $categories): ?int
    {
        $lower = Str::lower($text);

        $keywords = [
            'electron' => ['iphone', 'samsung', 'telephone', 'téléphone', 'pc', 'laptop', 'ordinateur', 'hp', 'dell', 'lenovo', 'macbook', 'tablette', 'airpods', 'ecouteur', 'écouteur', 'tv', 'tele', 'télé', 'camera', 'caméra'],
            'mode' => ['chaussure', 'robe', 'chemise', 'pantalon', 'veste', 'complet', 'boubou', 'sac', 'montre', 'basket', 'sneaker', 'vetement', 'vêtement', 'homme', 'femme'],
            'maison' => ['table', 'chaise', 'lit', 'matelas', 'canape', 'canapé', 'frigo', 'climatiseur', 'ventilateur', 'cuisine', 'meuble', 'armoire'],
            'loisir' => ['ps4', 'ps5', 'xbox', 'console', 'velo', 'vélo', 'ballon', 'sport', 'guitare', 'jeu'],
        ];

        foreach ($categories as $category) {
            $catLower = Str::lower($category->name);
            if (Str::contains($lower, $catLower)) {
                return $category->id;
            }
            foreach ($keywords as $catFragment => $words) {
                if (Str::contains($catLower, $catFragment) && Str::contains($lower, $words)) {
                    return $category->id;
                }
            }
        }

        return null;
    }
}
