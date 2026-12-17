<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Orchard\DTO\SupportState;

/**
 * Composer refuses to install versions with known vulnerabilities. If composer.json allows no
 * others, as with every Laravel version that no longer gets fixes, the whole update fails.
 */
final class AdvisoryBlock
{
    public const REASON = 'Composer blocks vulnerable versions';

    /**
     * @param string $output What Composer printed when it failed
     * @return list<string> The packages without any version that Composer would install
     */
    public static function packages(string $output): array
    {
        preg_match_all(
            '~found ([a-z0-9_.-]+/[a-z0-9_.-]+)\[[^\]]*\] but [^"\n]{0,40}not loaded, because [^"\n]{0,20}affected by security advisories~i',
            $output,
            $matches,
        );

        return array_values(array_unique($matches[1]));
    }

    /**
     * What lets Composer install them anyway. Its block on known malware stays on.
     *
     * @param string $output What Composer printed when it failed
     * @return array<string, string>
     */
    public static function environment(string $output): array
    {
        // Composer 2.9 has only one switch, and mentions another setting
        return str_contains($output, 'policy.advisories')
            ? ['COMPOSER_POLICY_ADVISORIES_BLOCK' => '0']
            : ['COMPOSER_NO_SECURITY_BLOCKING' => '1'];
    }

    /**
     * Composer's message has hundreds of identifiers. This says what they mean.
     */
    public static function explain(string $output, Project $project): string
    {
        $lines = ['Every version that composer.json allows of these packages has known vulnerabilities, so Composer installs none of them:'];

        foreach (self::packages($output) as $package) {
            $isRequired = preg_match('~Root composer\.json requires ' . preg_quote($package, '~') . ' (.+?)(?:,| ->) ~', $output, $match) === 1;
            $support    = $package === 'laravel/framework' ? $project->laravelSupport : null;

            $lines[] = sprintf(
                '  %s%s%s',
                $package,
                $isRequired ? ' ' . $match[1] : ' (required by other packages)',
                $support?->state === SupportState::ENDED ? sprintf(' – Laravel %s: %s', $support->version, $support->describe()) : '',
            );
        }

        $lines[] = 'The real fix is a newer major version of them in composer.json.';
        $lines[] = 'Until then, "orchard update --allow-vulnerable" installs the newest versions it allows, which often have fewer.';

        return implode("\n", $lines);
    }
}
