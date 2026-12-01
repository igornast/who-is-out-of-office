<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Tests\_fixtures\ProfilePhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\WebDriverBy;

beforeEach(function (): void {
    static::bootKernel();
    $entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $user = $entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);

    expect($user)->toBeInstanceOf(User::class);

    $this->editUrl = sprintf('/app/dashboard/my-organization/%s/edit', $user->id->toString());
});

afterEach(function (): void {
    ProfilePhotoFixture::cleanup();
});

it('refuses an oversized photo on the admin user form before submitting', function (int $bytes): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->request('GET', $this->editUrl);
    $client->waitFor('[data-ea-fileupload-field]');

    $input = $client->getWebDriver()->findElement(WebDriverBy::cssSelector('input[name="User[profileImageUrl][file]"]'));
    $input->sendKeys(ProfilePhotoFixture::jpegOfSize($bytes));
    $client->waitForElementToContain('.ea-fileupload + .invalid-feedback', 'This photo is too large. The maximum size is 15 MB.');

    expect($client->getWebDriver()->findElement(WebDriverBy::cssSelector('.ea-fileupload + .invalid-feedback'))->isDisplayed())->toBeTrue()
        ->and($client->executeScript('return document.querySelector("input[name=\"User[profileImageUrl][file]\"]").value'))->toBe('')
        ->and($client->executeScript('return document.querySelectorAll("[data-ea-fileupload-card][data-new-file]").length'))->toBe(0);
})->with([
    '22 MB' => 22_000_000,
    '30 MB' => 30_000_000,
]);

it('shows one message after two oversized picks', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->request('GET', $this->editUrl);
    $client->waitFor('[data-ea-fileupload-field]');

    $input = $client->getWebDriver()->findElement(WebDriverBy::cssSelector('input[name="User[profileImageUrl][file]"]'));
    $input->sendKeys(ProfilePhotoFixture::jpegOfSize(16_000_000));
    $client->waitForElementToContain('.ea-fileupload + .invalid-feedback', 'This photo is too large. The maximum size is 15 MB.');
    $client->executeScript('document.querySelector(".ea-fileupload + .invalid-feedback").setAttribute("data-stale", "");');

    $input->sendKeys(ProfilePhotoFixture::jpegOfSize(16_000_000));
    $client->wait(5)->until(static fn () => 0 === (int) $client->executeScript('return document.querySelectorAll(".ea-fileupload ~ .invalid-feedback[data-stale]").length;')
        && null !== $client->executeScript('return document.querySelector(".ea-fileupload + .invalid-feedback");'));

    expect($client->executeScript('return document.querySelectorAll(".ea-fileupload ~ .invalid-feedback").length'))->toBe(1)
        ->and($client->executeScript('return document.querySelector(".ea-fileupload + .invalid-feedback").textContent'))->toBe('This photo is too large. The maximum size is 15 MB.');
});

it('accepts a photo of exactly the limit and clears the message', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->request('GET', $this->editUrl);
    $client->waitFor('[data-ea-fileupload-field]');

    $input = $client->getWebDriver()->findElement(WebDriverBy::cssSelector('input[name="User[profileImageUrl][file]"]'));
    $input->sendKeys(ProfilePhotoFixture::jpegOfSize(16_000_000));
    $client->waitForElementToContain('.ea-fileupload + .invalid-feedback', 'This photo is too large. The maximum size is 15 MB.');

    $input->sendKeys(ProfilePhotoFixture::jpegOfSize(UserProfileDTO::PROFILE_IMAGE_MAX_BYTES));
    $client->wait(5)->until(static fn () => 0 === (int) $client->executeScript('return document.querySelectorAll(".ea-fileupload ~ .invalid-feedback").length;'));

    expect($client->executeScript('return document.querySelectorAll("[data-ea-fileupload-card][data-new-file]").length'))->toBe(1)
        ->and($client->executeScript('return document.querySelector("input[name=\"User[profileImageUrl][file]\"]").files.length'))->toBe(1);
});
