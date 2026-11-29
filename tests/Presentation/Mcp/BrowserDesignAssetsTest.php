<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Presentation\Mcp;

use DDD\Presentation\Mcp\Client\Browser\BrowserDesignAssetsMCPPackage;
use PHPUnit\Framework\TestCase;

/** F1: the renderer names a file's kind in the singular, the sink files by the asked kind in the plural */
class BrowserDesignAssetsTest extends TestCase
{
    public function testTheRendererKindIsMappedToTheAskedKind(): void
    {
        self::assertSame('stylesheets', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('stylesheet'));
        self::assertSame('screenshots', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('screenshot'));
        self::assertSame('fonts', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('font'));
        self::assertSame('logo', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('logo'));
    }

    public function testAKindAlreadyInThePluralOrUnknownStaysAsItIs(): void
    {
        self::assertSame('fonts', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('fonts'), 'an older renderer that already writes the plural keeps working');
        self::assertSame('media', BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind('media'));
        self::assertNull(BrowserDesignAssetsMCPPackage::mapRendererKindToAssetKind(null));
    }

    public function testEveryMappedKindIsAnAskableKind(): void
    {
        foreach (BrowserDesignAssetsMCPPackage::RENDERER_KIND_TO_ASSET_KIND as $rendererKind => $assetKind) {
            self::assertContains($assetKind, BrowserDesignAssetsMCPPackage::ASSET_KINDS, $rendererKind . ' maps to a kind the tool offers');
        }
    }
}
