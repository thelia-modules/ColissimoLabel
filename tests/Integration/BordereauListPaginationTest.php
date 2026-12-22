<?php

declare(strict_types=1);

namespace ColissimoLabel\Tests\Integration;

use ColissimoLabel\ColissimoLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The delivery slips are listed 20 per page, the newest first.
 */
final class BordereauListPaginationTest extends WebIntegrationTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();

        $this->getService('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($admin): void {
                $session = $event->getRequest()->getSession();
                $session->start();
                $session->set('thelia.admin_user', $admin);
            },
            200,
        );

        ColissimoLabel::checkLabelFolder();
        for ($number = 1; $number <= 45; ++$number) {
            $file = ColissimoLabel::BORDEREAU_FOLDER.\DIRECTORY_SEPARATOR.sprintf('bordereau_2000-01-01_00-00-%02d.pdf', $number);
            file_put_contents($file, 'slip');
            $this->files[] = $file;
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    #[Test]
    public function theFirstPageHoldsTheTwentyNewestSlips(): void
    {
        $names = $this->slipsOfPage('');

        self::assertCount(20, $names);
        self::assertSame('bordereau_2000-01-01_00-00-45.pdf', $names[0]);
        self::assertSame('bordereau_2000-01-01_00-00-26.pdf', $names[19]);
    }

    #[Test]
    public function theFollowingPageGoesOnWithTheOlderOnes(): void
    {
        $names = $this->slipsOfPage('?page=2');

        self::assertCount(20, $names);
        self::assertSame('bordereau_2000-01-01_00-00-25.pdf', $names[0]);
    }

    public static function pagesThatDoNotExist(): iterable
    {
        yield 'past the end' => ['?page=99'];
        yield 'zero' => ['?page=0'];
        yield 'negative' => ['?page=-1'];
        yield 'not a number' => ['?page=abc'];
        yield 'empty' => ['?page='];
        yield 'a list' => ['?page[]=1'];
        yield 'too large for an integer' => ['?page=99999999999999999999'];
    }

    #[Test]
    #[DataProvider('pagesThatDoNotExist')]
    public function aPageThatDoesNotExistShowsTheLastOne(string $query): void
    {
        $names = $this->slipsOfPage($query);

        self::assertCount(5, $names);
        self::assertSame('bordereau_2000-01-01_00-00-01.pdf', $names[4]);
    }

    /**
     * @return list<string>
     */
    private function slipsOfPage(string $query): array
    {
        $page = $this->client->request('GET', '/admin/module/ColissimoLabel/bordereaux'.$query);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $page->filter('a[target="_blank"][href*="/bordereau/download"]')
            ->each(static fn (Crawler $link): string => trim($link->text()));
    }
}
