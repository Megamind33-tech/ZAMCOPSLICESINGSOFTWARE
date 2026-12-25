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

namespace SolidInvoice\CoreBundle\Twig\Extension;

use Carbon\Carbon;
use DateTimeInterface;
use Override;
use SolidInvoice\CoreBundle\Branding\BrandImage;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\ResolvedHost;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Listener\HostRoutingListener;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\SolidInvoiceCoreBundle;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Toggler\ToggleInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Ulid;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;
use function base64_decode;
use function getimagesizefromstring;
use function implode;
use function is_array;
use function is_numeric;
use function min;
use function round;

/**
 * @see \SolidInvoice\CoreBundle\Tests\Twig\Extension\GlobalExtensionTest
 */
class GlobalExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(
        private readonly Calculator $calculator,
        private readonly Generator $pdfGenerator,
        private readonly SystemConfig $systemConfig,
        private readonly RequestStack $requestStack,
        private readonly CompanySelector $companySelector,
        private readonly ?string $installed,
        private readonly ToggleInterface $toggler,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException|ServiceCircularReferenceException|ServiceNotFoundException
     */
    public function getGlobals(): array
    {
        return [
            'query' => $this->getQuery(),
            // Hide the version in SaaS mode: hosted deployments often run dev builds,
            // and exposing "3.1.x-dev" in footers/emails looks unprofessional
            'app_version' => $this->toggler->isActive('saas_enabled') ? null : SolidInvoiceCoreBundle::VERSION,
            'app_name' => SolidInvoiceCoreBundle::APP_NAME,
        ];
    }

    /**
     * @return array<string, string>
     *
     * @throws ServiceCircularReferenceException|ServiceNotFoundException
     */
    protected function getQuery(): array
    {
        $request = $this->requestStack->getCurrentRequest();

        if (! $request instanceof Request) {
            return [];
        }

        $params = array_merge($request->query->all(), $request->attributes->all());

        foreach (array_keys($params) as $key) {
            if (str_starts_with($key, '_')) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    /**
     * @return TwigFilter[]
     */
    #[Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('percentage', $this->calculator->calculatePercentage(...)),

            new TwigFilter('diff', $this->dateDiff(...)),

            new TwigFilter('md5', 'md5'),

            new TwigFilter('repeat', fn (string $string, int $times): string => str_repeat($string, $times)),
        ];
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('icon', $this->displayIcon(...), ['is_safe' => ['html']]),

            new TwigFunction('app_logo', $this->displayAppLogo(...), ['is_safe' => ['html']]),

            new TwigFunction('document_logo', $this->documentLogo(...), ['is_safe' => ['html']]),

            new TwigFunction('document_watermark', static fn (): string => 'data:image/jpeg;base64,' . BrandImage::Watermark->base64()),

            new TwigFunction('company_name', function (): string {
                if ($this->companySelector->getCompany() instanceof Ulid) {
                    return $this->systemConfig->get('system/company/company_name') ?? SolidInvoiceCoreBundle::APP_NAME;
                }

                return SolidInvoiceCoreBundle::APP_NAME;
            }),

            new TwigFunction('company_id', $this->companySelector->getCompany(...)),

            new TwigFunction('can_print_pdf', $this->pdfGenerator->canPrintPdf(...)),

            new TwigFunction('is_custom_domain', $this->isCustomDomain(...)),
        ];
    }

    public function isCustomDomain(): bool
    {
        $request = $this->requestStack->getMainRequest();
        $resolved = $request?->attributes->get(HostRoutingListener::REQUEST_ATTR);

        return $resolved instanceof ResolvedHost && $resolved->isCustomDomain();
    }

    /**
     * @throws InvalidArgumentException|ServiceCircularReferenceException|ServiceNotFoundException
     */
    public function displayAppLogo(string $width = 'auto', ?Company $company = null, bool $showDefault = false, bool $showOnlyAppIcon = false): string
    {
        if ($showOnlyAppIcon) {
            $logo = $showDefault ? 'png|' . BrandImage::Icon->base64() : null;
        } else {
            $logo = $this->installed && $this->companySelector->getCompany() instanceof Ulid ? $this->systemConfig->get('system/company/logo', $company) : null;

            if ($showDefault || ($this->installed && ! $this->companySelector->getCompany() instanceof Ulid)) {
                $logo ??= 'png|' . BrandImage::Logo->base64();
            }
        }

        if (null === $logo) {
            return '';
        }

        [$type, $logo] = explode('|', $logo);

        // Callers pass a width that suits a square logo. A wide one gets more, up to three times as much.
        if (is_numeric($width) && is_array($size = @getimagesizefromstring((string) base64_decode($logo, true))) && $size[0] > $size[1]) {
            $width = (string) round((float) $width * min(3, $size[0] / $size[1]));
        }

        return sprintf(
            '<img src="data:image/%s;base64,%s" class="navbar-brand-image m-2" width="%s" alt="%s"/>',
            htmlspecialchars($type, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($logo, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $width, ENT_QUOTES, 'UTF-8'),
            SolidInvoiceCoreBundle::APP_NAME,
        );
    }

    /**
     * The head of an invoice: the logo the office uploaded, or else the one it prints on its documents.
     */
    public function documentLogo(): string
    {
        $logo = $this->installed && $this->companySelector->getCompany() instanceof Ulid ? $this->systemConfig->get('system/company/logo') : null;

        if (null === $logo || 'png|' . BrandImage::Logo->base64() === $logo) {
            $logo = 'png|' . BrandImage::DocumentLogo->base64();
        }

        [$type, $data] = explode('|', $logo);

        return sprintf('<img src="data:image/%s;base64,%s" style="width:68mm;max-height:24mm" alt="%s"/>', htmlspecialchars($type, ENT_QUOTES), htmlspecialchars($data, ENT_QUOTES), SolidInvoiceCoreBundle::APP_NAME);
    }

    /**
     * @param list<string> $options
     */
    public function displayIcon(string $iconName, array $options = []): string
    {
        $class = sprintf('fa fa-%s', $iconName);

        if ([] !== $options) {
            $class .= ' ' . implode(' ', $options);
        }

        return sprintf('<i class="%s"></i>', $class);
    }

    /**
     * Returns a human-readable diff for dates.
     */
    public function dateDiff(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->diffForHumans();
    }
}
