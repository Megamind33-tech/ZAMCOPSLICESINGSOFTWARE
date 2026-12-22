<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\LicensingBundle\Service;

use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function hash;
use function hash_equals;
use function random_bytes;
use function sprintf;

/**
 * Issued PDFs on disk, outside the web root, readable only through the application.
 */
final readonly class DocumentStorage
{
    public function __construct(
        #[Autowire(env: 'SOLIDINVOICE_DOCUMENT_DIR')]
        private string $documentDir,
        private Filesystem $filesystem,
    ) {
    }

    /** Stores a new file and returns its path. Every file gets a fresh random name, so none is ever overwritten. */
    public function store(string $folder, string $pdf): string
    {
        $path = sprintf('%s/%s.pdf', $folder, bin2hex(random_bytes(16)));
        $file = Path::join($this->documentDir, $path);

        $this->filesystem->mkdir(Path::getDirectory($file), 0o700);
        $this->filesystem->dumpFile($file, $pdf);
        $this->filesystem->chmod($file, 0o600);

        return $path;
    }

    public function read(IssuedDocument $document): string
    {
        $file = Path::join($this->documentDir, $document->getStoragePath());

        if (! $this->filesystem->exists($file)) {
            throw LicensingException::because(sprintf('The stored file of %s is missing.', $document->getNumber()));
        }

        $pdf = $this->filesystem->readFile($file);

        if (! hash_equals($document->getSha256(), hash('sha256', $pdf))) {
            throw LicensingException::because(sprintf('The stored file of %s has been altered since it was issued.', $document->getNumber()));
        }

        return $pdf;
    }
}
