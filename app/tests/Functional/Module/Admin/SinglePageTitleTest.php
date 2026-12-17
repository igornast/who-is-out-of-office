<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use Symfony\Component\DomCrawler\Crawler;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->em = static::getContainer()->get('doctrine')->getManager();

    $this->admin = $this->em->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $this->client->loginUser($this->admin);
});

it('shows the employee balance history title once', function (): void {
    $crawler = $this->client->request('GET', '/app/balance-history');

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('head > title')->text())->toBe('Balance History')
        ->and($crawler->filter('.content-header p')->text())->toBe('Where your leave days went, newest change first.')
        ->and(pageHeadings($crawler))->toBe(['Balance History']);
});

it('shows the admin balance history title once', function (): void {
    $target = $this->em->getRepository(User::class)->findOneBy(['email' => 'manager@whoisooo.app']);
    $title = sprintf('%s %s · Balance History', $target->firstName, $target->lastName);

    $crawler = $this->client->request('GET', sprintf('/app/my-organization/%s/balance-history', $target->id->toString()));

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('head > title')->text())->toBe($title)
        ->and($crawler->filter('.content-header p')->text())->toBe('Where this employee’s leave days went, newest change first.')
        ->and(pageHeadings($crawler))->toBe([$title]);
});

it('shows the what\'s new title once', function (): void {
    $crawler = $this->client->request('GET', '/app/whats-new');

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('head > title')->text())->toBe('What\'s new')
        ->and(pageHeadings($crawler))->toBe(["What's new"]);
});

/**
 * @return list<string>
 */
function pageHeadings(Crawler $crawler): array
{
    return $crawler->filter('.main-content h1')->each(static fn (Crawler $node): string => $node->text());
}
