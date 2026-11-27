<?php

declare(strict_types=1);

namespace Scrapfly;

use Scrapfly\Exception\ConfigException;

/** Domains (including subdomains) and IP addresses a Cloud Browser session can allow or block. */
final readonly class NetworkPolicy
{
    /**
     * @param list<string> $allow
     * @param list<string> $block
     */
    public function __construct(public array $allow = [], public array $block = [])
    {
        foreach ([$allow, $block] as $hosts) {
            if (!array_is_list($hosts)) {
                throw new ConfigException('Network policy hosts must be a list');
            }
            foreach ($hosts as $host) {
                if (!is_string($host) || trim($host) === '') {
                    throw new ConfigException('A network policy host must be a non-empty string');
                }
            }
        }
    }

    public static function allow(string $host, string ...$hosts): self
    {
        return new self(allow: [$host, ...array_values($hosts)]);
    }

    public static function block(string $host, string ...$hosts): self
    {
        return new self(block: [$host, ...array_values($hosts)]);
    }

    public function toQueryValue(): ?string
    {
        $rules = array_filter(['allow' => $this->allow, 'block' => $this->block]);

        return $rules === [] ? null : Util::json($rules);
    }
}
