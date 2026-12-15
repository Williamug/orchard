<?php

declare(strict_types=1);

namespace Orchard\DTO;

/**
 * Whether a version of Laravel or PHP still gets fixes.
 */
final readonly class SupportStatus
{
    /** Security support that ends within this many days is about to end */
    public const SOON_DAYS = 90;

    /**
     * @param string      $product         Laravel or PHP
     * @param string      $version         The release cycle, such as 12 or 8.3
     * @param string|null $until           When the current kind of support ends, or ended. Null if not known.
     * @param string|null $basis           What the PHP version was read from
     */
    public function __construct(
        public string $product,
        public string $version,
        public SupportState $state,
        public ?string $until = null,
        public bool $endsSoon = false,
        public ?string $basis = null,
    ) {}

    /**
     * Whether it lacks security fixes now, or will soon.
     */
    public function needsAttention(): bool
    {
        return $this->state === SupportState::ENDED || $this->endsSoon;
    }

    /**
     * For example "security fixes only, until 24 Feb 2027".
     */
    public function describe(): string
    {
        $date = $this->until !== null ? (new \DateTimeImmutable($this->until))->format('j M Y') : null;

        return match ($this->state) {
            SupportState::SUPPORTED => $date !== null ? sprintf('supported, bug fixes until %s', $date) : 'supported',
            SupportState::SECURITY  => $date !== null ? sprintf('security fixes only, until %s', $date) : 'security fixes only',
            SupportState::ENDED     => $date !== null ? sprintf('no security fixes since %s', $date) : 'no security fixes',
            SupportState::UNKNOWN   => 'not in Orchard\'s support dates yet. Run "orchard self-update".',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version'    => $this->version,
            'state'      => $this->state->value,
            'until'      => $this->until,
            'ends_soon'  => $this->endsSoon,
            'basis'      => $this->basis,
            'summary'    => $this->describe(),
        ];
    }
}
