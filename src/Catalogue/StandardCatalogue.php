<?php
namespace App\Catalogue;

use Symfony\Component\Yaml\Yaml;

/**
 * The components, tasks and starter plans that ship with the application,
 * read from catalogue.yaml.
 */
class StandardCatalogue
{
    private string $file;

    private ?array $data = null;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? __DIR__ . '/catalogue.yaml';
    }

    /**
     *
     * @return array code => ['name' => string, 'translations' => array]
     */
    public function getComponents(): array
    {
        return $this->load()['components'];
    }

    /**
     *
     * @return array code => ['component' => ?string, 'name' => string, 'translations' => array]
     */
    public function getTasks(): array
    {
        return $this->load()['tasks'];
    }

    /**
     *
     * @return array key => ['name' => string, 'translations' => array, 'lines' => [task code => ['distance' => ?int, 'months' => ?int, 'notes' => ?string]]]
     */
    public function getTemplates(): array
    {
        return $this->load()['templates'];
    }

    public function hasTemplate(string $key): bool
    {
        return array_key_exists($key, $this->getTemplates());
    }

    private function load(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $raw = Yaml::parseFile($this->file);
        $data = ['components' => [], 'tasks' => [], 'templates' => []];

        foreach ($raw['components'] ?? [] as $code => $component) {
            $data['components'][(string) $code] = [
                'name' => (string) $component['name'],
                'translations' => $component['translations'] ?? [],
            ];
        }

        foreach ($raw['tasks'] ?? [] as $code => $task) {
            $component = $task['component'] ?? null;
            if ($component !== null && ! array_key_exists($component, $data['components'])) {
                throw new \RuntimeException(sprintf('Catalogue task "%s" names the unknown component "%s".', $code, $component));
            }

            $data['tasks'][(string) $code] = [
                'component' => $component,
                'name' => (string) $task['name'],
                'translations' => $task['translations'] ?? [],
            ];
        }

        foreach ($raw['templates'] ?? [] as $key => $template) {
            $lines = [];
            foreach ($template['lines'] ?? [] as $taskCode => $line) {
                if (! array_key_exists($taskCode, $data['tasks'])) {
                    throw new \RuntimeException(sprintf('Catalogue template "%s" names the unknown task "%s".', $key, $taskCode));
                }

                $lines[(string) $taskCode] = [
                    'distance' => $line['distance'] ?? null,
                    'months' => $line['months'] ?? null,
                    'notes' => $line['notes'] ?? null,
                ];
            }

            $data['templates'][(string) $key] = [
                'name' => (string) $template['name'],
                'translations' => $template['translations'] ?? [],
                'lines' => $lines,
            ];
        }

        return $this->data = $data;
    }
}
