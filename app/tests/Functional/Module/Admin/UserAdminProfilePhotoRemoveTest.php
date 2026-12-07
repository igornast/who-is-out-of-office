<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Tests\_fixtures\ProfilePhotoFixture;
use App\Tests\_fixtures\StoredProfilePhotoFixture;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DomCrawler\Form;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);

    expect($admin)->toBeInstanceOf(User::class);

    $this->client->loginUser($admin);
    $uploadDirectory = StoredProfilePhotoFixture::uploadDirectory(static::getContainer());
    $this->fileName = StoredProfilePhotoFixture::store($uploadDirectory);
    $this->filePath = sprintf('%s/%s', $uploadDirectory, $this->fileName);
    $user = new User(
        id: Uuid::uuid4(),
        firstName: 'Photo',
        lastName: 'Remove',
        email: sprintf('photo-remove-%s@example.com', Uuid::uuid4()->toString()),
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
    ProfilePhotoFixture::cleanup();
});

function reloadPhotoRemoveTestUser(): User
{
    test()->entityManager->clear();
    $user = test()->entityManager->find(User::class, test()->userId);

    expect($user)->toBeInstanceOf(User::class);

    return $user;
}

function submitPhotoRemoval(Form $form, string $fileName): void
{
    test()->client->submit($form, [
        'User[profileImageUrl][deleted_files]' => json_encode([$fileName]),
    ]);
}

it('removes the photo file and clears the stored name when the admin deletes the photo and saves', function (): void {
    $crawler = $this->client->request('GET', $this->editUrl);

    expect($crawler->filter(sprintf('[data-ea-fileupload-card][data-filename="%s"]', $this->fileName)))->toHaveCount(1);

    submitPhotoRemoval($crawler->selectButton('saveAndReturn')->form(), $this->fileName);
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and(file_exists($this->filePath))->toBeFalse()
        ->and($reloadedUser->profileImageUrl)->toBeNull();
});

it('removes the photo after an invalid submit when the admin saves again', function (): void {
    $crawler = $this->client->request('GET', $this->editUrl);
    $form = $crawler->selectButton('saveAndReturn')->form();
    $form['User[profileImageUrl][file]']->upload(ProfilePhotoFixture::jpegOfSize(UserProfileDTO::PROFILE_IMAGE_MAX_BYTES + 1_000_000));
    submitPhotoRemoval($form, $this->fileName);

    expect($this->client->getResponse()->getStatusCode())->toBe(422)
        ->and(file_exists($this->filePath))->toBeTrue()
        ->and($this->client->getCrawler()->filter(sprintf('[data-ea-fileupload-card][data-filename="%s"]', $this->fileName)))->toHaveCount(1)
        ->and($this->client->getCrawler()->filter('input[name="User[profileImageUrl][deleted_files]"]')->attr('value'))
        ->toBe(json_encode([$this->fileName]));

    $form = $this->client->getCrawler()->selectButton('saveAndReturn')->form();
    $this->client->submit($form);
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and(file_exists($this->filePath))->toBeFalse()
        ->and($reloadedUser->profileImageUrl)->toBeNull();
});

it('keeps an uploaded photo when the admin saves without touching it', function (): void {
    $crawler = $this->client->request('GET', $this->editUrl);
    $this->client->submit($crawler->selectButton('saveAndReturn')->form());
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and(file_exists($this->filePath))->toBeTrue()
        ->and($reloadedUser->profileImageUrl)->toBe($this->fileName);
});

it('keeps a remote photo URL when the admin saves without touching it', function (): void {
    $remotePhotoUrl = 'https://example.com/photo.png';
    $user = reloadPhotoRemoveTestUser();
    $user->profileImageUrl = $remotePhotoUrl;
    $this->entityManager->flush();

    $crawler = $this->client->request('GET', $this->editUrl);
    $this->client->submit($crawler->selectButton('saveAndReturn')->form());
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and($reloadedUser->profileImageUrl)->toBe($remotePhotoUrl);
});

it('keeps a remote photo URL when the delete fields are forged', function (): void {
    $remotePhotoUrl = 'https://example.com/photo.png';
    $user = reloadPhotoRemoveTestUser();
    $user->profileImageUrl = $remotePhotoUrl;
    $this->entityManager->flush();

    $crawler = $this->client->request('GET', $this->editUrl);
    $form = $crawler->selectButton('saveAndReturn')->form();
    $form['User[profileImageUrl][delete]']->tick();
    submitPhotoRemoval($form, 'photo.png');
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and($reloadedUser->profileImageUrl)->toBe($remotePhotoUrl);
});

it('replaces the photo and deletes the old file when the admin deletes it and picks a new one', function (): void {
    $crawler = $this->client->request('GET', $this->editUrl);
    $form = $crawler->selectButton('saveAndReturn')->form();
    $form['User[profileImageUrl][file]']->upload(ProfilePhotoFixture::jpegOfSize(10_000));
    submitPhotoRemoval($form, $this->fileName);
    $reloadedUser = reloadPhotoRemoveTestUser();
    $newFilePath = sprintf('%s/%s', StoredProfilePhotoFixture::uploadDirectory(static::getContainer()), $reloadedUser->profileImageUrl);
    StoredProfilePhotoFixture::track($newFilePath);

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and(file_exists($this->filePath))->toBeFalse()
        ->and($reloadedUser->profileImageUrl)->not->toBeEmpty()
        ->and($reloadedUser->profileImageUrl)->not->toBe($this->fileName)
        ->and(file_exists($newFilePath))->toBeTrue();
});

it('removes the photo file and clears the stored name when a manager deletes the photo and saves', function (): void {
    $manager = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'manager@whoisooo.app']);
    expect($manager)->toBeInstanceOf(User::class);

    $this->client->loginUser($manager);
    $crawler = $this->client->request('GET', $this->editUrl);

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter(sprintf('[data-ea-fileupload-card][data-filename="%s"]', $this->fileName)))->toHaveCount(1);

    submitPhotoRemoval($crawler->selectButton('saveAndReturn')->form(), $this->fileName);
    $reloadedUser = reloadPhotoRemoveTestUser();

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and(file_exists($this->filePath))->toBeFalse()
        ->and($reloadedUser->profileImageUrl)->toBeNull();
});
