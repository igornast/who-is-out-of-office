<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Tests\_fixtures\StoredProfilePhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\WebDriverBy;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    static::bootKernel();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $uploadDirectory = StoredProfilePhotoFixture::uploadDirectory(static::getContainer());
    $this->fileName = StoredProfilePhotoFixture::store($uploadDirectory);
    $this->filePath = sprintf('%s/%s', $uploadDirectory, $this->fileName);
    $user = new User(
        id: Uuid::uuid4(),
        firstName: 'Photo',
        lastName: 'Remove Browser',
        email: sprintf('photo-remove-browser-%s@example.com', Uuid::uuid4()->toString()),
        password: 'password',
        isActive: true,
        profileImageUrl: $this->fileName,
    );

    $this->entityManager->persist($user);
    $this->entityManager->flush();
    $this->userId = $user->id;
    $this->editUrl = sprintf('/app/dashboard/my-organization/%s/edit', $user->id->toString());
});

afterEach(function (): void {
    $this->entityManager->clear();
    $user = $this->entityManager->find(User::class, $this->userId);

    if ($user instanceof User) {
        $this->entityManager->remove($user);
        $this->entityManager->flush();
    }

    StoredProfilePhotoFixture::cleanup();
});

it('removes the photo when the admin clicks X on the photo card and saves', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->request('GET', $this->editUrl);
    $client->waitFor(sprintf('[data-ea-fileupload-card][data-filename="%s"]', $this->fileName));
    $client->getWebDriver()->findElement(
        WebDriverBy::cssSelector('[data-ea-fileupload-card] [data-ea-fileupload-delete-card]'),
    )->click();
    $client->getWebDriver()->findElement(
        WebDriverBy::cssSelector('button.action-saveAndReturn'),
    )->click();
    $client->wait(10)->until(static fn () => !str_contains($client->getCurrentURL(), '/edit'));

    clearstatcache();
    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->find(User::class, $this->userId);

    expect($reloadedUser)->toBeInstanceOf(User::class)
        ->and(file_exists($this->filePath))->toBeFalse()
        ->and($reloadedUser->profileImageUrl)->toBeNull();
});
