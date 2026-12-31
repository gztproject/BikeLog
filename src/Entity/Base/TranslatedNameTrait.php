<?php
namespace App\Entity\Base;

use Doctrine\ORM\Mapping as ORM;

/**
 * A name with optional translations.
 *
 * The name is what is shown when the reader's language has no translation, so
 * something typed in only once is still shown everywhere.
 */
trait TranslatedNameTrait
{
    /**
     *
     * @ORM\Column(type="string", length=255)
     */
    private $name;

    /**
     * Names in other languages, by locale code.
     *
     * @ORM\Column(type="json", nullable=true)
     */
    private $translations;

    /**
     * Returns the default name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the translated names, by locale code.
     *
     * @return array
     */
    public function getTranslations(): array
    {
        return $this->translations ?? [];
    }

    /**
     * Returns the name in the given language, or the default name if it has
     * not been translated.
     *
     * @param string|null $locale
     * @return string
     */
    public function getLocalizedName(?string $locale): string
    {
        if ($locale === null) {
            return $this->name;
        }

        $translations = $this->getTranslations();
        // "sl_SI" falls back to "sl".
        foreach ([$locale, substr($locale, 0, 2)] as $candidate) {
            if (trim((string) ($translations[$candidate] ?? '')) !== '') {
                return $translations[$candidate];
            }
        }

        return $this->name;
    }

    /**
     * Stores the name and its translations, dropping empty ones.
     *
     * @param string $name
     * @param array|null $translations
     */
    private function setNames(string $name, ?array $translations): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            throw new \InvalidArgumentException("A name can't be empty.");
        }

        $clean = [];
        foreach ($translations ?? [] as $locale => $translation) {
            $translation = trim(preg_replace('/\s+/u', ' ', (string) $translation));
            if ($translation !== '') {
                $clean[(string) $locale] = $translation;
            }
        }
        ksort($clean);

        $this->name = $name;
        $this->translations = empty($clean) ? null : $clean;
    }
}
