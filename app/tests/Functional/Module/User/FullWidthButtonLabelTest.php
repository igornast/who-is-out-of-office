<?php

declare(strict_types=1);

beforeEach(function (): void {
    createPantherClient()->request('GET', '/logout');

    $kernel = static::bootKernel();
    $this->entityManager = $kernel->getContainer()
        ->get('doctrine')
        ->getManager();
});

dataset('fullWidthButtonLabelCases', [
    'request page' => ['/password-reset/request', 'Forgot Password?', 'Send Reset Link'],
    'new password page' => ['/password-reset/%s', 'Reset Password', 'Reset Password'],
    'accept invitation page' => ['/invitation/test-invitation-token-abc123', 'Complete Your Account', 'Create Account'],
]);

it('centres the label of the full-width button', function (string $path, string $pageHeading, string $buttonLabel): void {
    if (str_contains($path, '%s')) {
        $path = sprintf($path, createPasswordResetToken($this->entityManager, 'user@whoisooo.app'));
    }

    $client = createPantherClient();
    $client->request('GET', $path);
    $client->waitFor('.invitation-card button[type="submit"]');

    expect($client->getCrawler()->filter('.invitation-card h1')->text())->toBe($pageHeading)
        ->and($client->getCrawler()->filter('.invitation-card button[type="submit"]')->text())->toBe($buttonLabel);

    $metrics = $client->executeScript(<<<'JS'
        const button = document.querySelector('.invitation-card button[type="submit"]');
        const textNode = [...button.childNodes].find((node) => Node.TEXT_NODE === node.nodeType && node.textContent.trim() !== '');
        const text = textNode.textContent;
        const leadingWhitespace = text.length - text.trimStart().length;
        const trailingWhitespace = text.length - text.trimEnd().length;
        const range = new Range();
        range.setStart(textNode, leadingWhitespace);
        range.setEnd(textNode, text.length - trailingWhitespace);
        const labelRect = range.getBoundingClientRect();
        const buttonRect = button.getBoundingClientRect();

        return {
            buttonWidth: buttonRect.width,
            label: text.trim(),
            labelWidth: labelRect.width,
            centreOffset: Math.abs((labelRect.left + labelRect.width / 2) - (buttonRect.left + buttonRect.width / 2)),
        };
        JS);

    expect($metrics['label'])->toBe($buttonLabel)
        ->and($metrics['buttonWidth'])->toBeGreaterThan($metrics['labelWidth'] * 2)
        ->and($metrics['centreOffset'])->toBeLessThanOrEqual(1);
})->with('fullWidthButtonLabelCases');
