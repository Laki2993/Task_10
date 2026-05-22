<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class FindIssuesCommand extends Command
{
    protected $signature = 'github:find-issues {username} {--top=10}';
    protected $description = 'Подбирает good-first-issues под стек разработчика';

    public function handle()
    {
        $username = $this->argument('username');
        $top = $this->option('top');
        
        $this->info(" Анализирую пользователя: {$username}");
        
                $repos = $this->getUserRepos($username);
        
        if (empty($repos)) {
            $this->error("Не найдено репозиториев для {$username}");
            return 1;
        }
        
        $this->info(" Найдено репозиториев: " . count($repos));
        
        $languages = $this->analyzeLanguages($repos);
        
        $this->info("Основной стек: " . implode(', ', array_slice(array_keys($languages), 0, 3)));
        
     
        $issues = $this->searchGoodFirstIssues($languages);
        
        $this->info(" Найдено потенциальных issues: " . count($issues));
        
     
        $ranked = $this->rankIssues($languages, $issues, $top);
        
             $this->displayResults($ranked);
        
        return 0;
    }
    
    private function getUserRepos(string $username): array
    {
        $cacheKey = "github_repos_{$username}";
        
        return Cache::remember($cacheKey, 3600, function () use ($username) {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Accept' => 'application/vnd.github.v3+json',
                    'User-Agent' => 'Laravel-App'
                ])
                ->get("https://api.github.com/users/{$username}/repos", [
                    'per_page' => 100,
                    'sort' => 'updated'
                ]);
            
            if (!$response->successful()) {
                return [];
            }
            
            return $response->json();
        });
    }
    
    private function analyzeLanguages(array $repos): array
    {
        $languages = [];
        
        foreach ($repos as $repo) {
            $lang = $repo['language'] ?? null;
            if ($lang) {
                $languages[$lang] = ($languages[$lang] ?? 0) + 1;
            }
        }
        
        arsort($languages);
        
        return $languages;
    }
    
    private function searchGoodFirstIssues(array $languages): array
    {
        $topLanguages = array_slice(array_keys($languages), 0, 3);
        
        $query = 'label:"good first issue" state:open';
        
        foreach ($topLanguages as $lang) {
            $query .= " language:{$lang}";
        }
        
        $cacheKey = 'github_issues_' . md5($query);
        
        return Cache::remember($cacheKey, 1800, function () use ($query) {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Accept' => 'application/vnd.github.v3+json',
                    'User-Agent' => 'Laravel-App'
                ])
                ->get('https://api.github.com/search/issues', [
                    'q' => $query,
                    'per_page' => 50,
                    'sort' => 'updated'
                ]);
            
            if (!$response->successful()) {
                return [];
            }
            
            return $response->json()['items'] ?? [];
        });
    }
    
    private function rankIssues(array $languages, array $issues, int $top): array
    {
        if (empty($issues)) {
            return [];
        }
        
        $stack = implode(', ', array_slice(array_keys($languages), 0, 5));
        
        $issuesList = "";
        foreach (array_slice($issues, 0, 30) as $i => $issue) {
            $issuesList .= ($i + 1) . ". {$issue['title']}\n";
            $issuesList .= "   Репозиторий: {$issue['repository_url']}\n";
            $issuesList .= "   Ссылка: {$issue['html_url']}\n\n";
        }
        
        $token = env('GITHUB_TOKEN');
        
        $prompt = "Ты эксперт по подбору задач для разработчиков.

Стек разработчика: {$stack}

Список good-first-issues:
{$issuesList}

Отбери топ-{$top} самых релевантных задач для этого разработчика.
Для каждой задачи укажи:
- Почему она подходит
- Какой язык/технология совпадает

Ответь в формате JSON:
[
    {
        \"title\": \"название issue\",
        \"url\": \"ссылка\",
        \"reason\": \"почему подходит\",
        \"match_score\": 95
    }
]";
        
        $response = Http::withoutVerifying()
            ->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ])->post('https://models.inference.ai.azure.com/chat/completions', [
                'model' => 'gpt-4.1-nano',
                'messages' => [
                    ['role' => 'user', 'content' => $prompt]
                ],
                'temperature' => 0.3,
                'max_tokens' => 2000
            ]);
        
        if (!$response->successful()) {
            return array_slice($issues, 0, $top);
        }
        
        $result = $response->json()['choices'][0]['message']['content'] ?? '[]';
        $result = preg_replace('/```json\s*|\s*```/', '', $result);
        $result = trim($result);
        
        return json_decode($result, true) ?: [];
    }
    
    private function displayResults(array $ranked): void
    {
        if (empty($ranked)) {
            $this->warn("\n Не найдено подходящих issues");
            return;
        }
        
        $this->info("\n ТОП-{$this->option('top')} РЕКОМЕНДУЕМЫХ ЗАДАЧ:\n");
        
        foreach ($ranked as $i => $item) {
            $score = $item['match_score'] ?? 0;
            $scoreBar = str_repeat('█', min(20, $score / 5)) . str_repeat('░', 20 - min(20, $score / 5));
            
            $this->line("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
            $this->line(" #" . ($i + 1) . " " . $item['title']);
            $this->line(" Ссылка: {$item['url']}");
            $this->line(" Совместимость: {$scoreBar} {$score}%");
            $this->line(" Почему: {$item['reason']}");
            $this->line("");
        }
    }
}