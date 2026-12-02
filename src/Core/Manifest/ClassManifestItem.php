<?php

namespace SilverStripe\Core\Manifest;

/**
 * A class, interface, trait or enum found while parsing a file for the class manifest
 *
 * @internal This class is not a part of public API and will be deleted without a deprecation warning
 */
readonly class ClassManifestItem
{
    /**
     * @param 'class'|'interface'|'trait'|'enum' $kind
     * @param list<string> $extends
     * @param list<string> $interfaces
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $kind,
        public array $extends,
        public array $interfaces,
        public bool $fileMayReturnEarly,
    ) {
    }

    /**
     * @return list<string>
     */
    public function supertypes(): array
    {
        return [...$this->extends, ...$this->interfaces];
    }
}
