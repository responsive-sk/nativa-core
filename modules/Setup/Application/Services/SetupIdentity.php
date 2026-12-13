<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Modules\Database\Contracts\ConnectionInterface;
use Modules\Database\Infrastructure\Persistence\UnitOfWork;
use Modules\Settings\Infrastructure\Persistence\Repositories\SettingsRepository;

/**
 * SetupIdentity — the identity step, written through the settings owner.
 *
 * The wizard asks for the six values the site's shell already reads, and this
 * class is the only place that both validates them and writes them. Validation
 * runs before the transaction opens, so a malformed locale or address leaves
 * the settings table exactly as it was: `SettingsRepository::set()` per key in
 * a loop would otherwise store the first five and then refuse the sixth.
 *
 * The keys are literals, and deliberately so: the panel's Settings tab, the
 * shell providers and the seed rows all spell them, and none of those is the
 * owner of the word. `NameOwnershipContractTest` counts the places, which is
 * the tree's way of saying "this word is data, measure it".
 */
final readonly class SetupIdentity
{
    /**
     * The six keys the wizard writes, in the order the form asks for them.
     * Groups and public flags are the ones the seed rows already use, so the
     * wizard's rows read the same in the panel's Settings tab.
     *
     * @var array<string, array{group: string, public: bool}>
     */
    private const array KEYS = [
        'site_name'        => ['group' => 'general', 'public' => true],
        'site_description' => ['group' => 'general', 'public' => true],
        'timezone'         => ['group' => 'general', 'public' => false],
        'locale'           => ['group' => 'general', 'public' => true],
        'admin_email'      => ['group' => 'general', 'public' => false],
        'mail_from'        => ['group' => 'mail', 'public' => false],
    ];

    public function __construct(private ConnectionInterface $db)
    {
    }

    /**
     * The six keys, in the order the form asks for them.
     *
     * Public because the account step's proposal (`SetupDefaults`) has to name
     * the same six without spelling a second list: this class owns the shape of
     * the identity the wizard writes.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::KEYS);
    }

    /**
     * @param array<string, string> $identity the six keys, values as typed
     *
     * @throws InvalidArgumentException when a value is not usable; the message
     *                                  names the field
     */
    public function write(array $identity): void
    {
        $values = $this->validated($identity);

        (new UnitOfWork($this->db))->transaction(static function (ConnectionInterface $db) use ($values): void {
            $settings = new SettingsRepository($db);

            foreach (self::KEYS as $key => $row) {
                $settings->set($key, $values[$key], $row['group'], $row['public']);
            }
        });
    }

    /**
     * The values a form submission would store, or a refusal naming the field.
     *
     * @param array<string, string> $identity
     *
     * @throws InvalidArgumentException
     *
     * @return array<string, string>
     */
    public function validated(array $identity): array
    {
        $values = [];

        foreach (array_keys(self::KEYS) as $key) {
            $values[$key] = trim($identity[$key] ?? '');
        }

        if ('' === $values['site_name']) {
            throw new InvalidArgumentException('site_name must not be empty.');
        }

        // `ll_CC`, which is what every translation directory and locale
        // preference in this tree already uses. `sk-SK` is the BCP 47 form and
        // is refused here on purpose: one spelling, or the store and the reader
        // disagree about which locale is current.
        if (1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $values['locale'])) {
            throw new InvalidArgumentException(sprintf(
                'locale must be ll_CC (got "%s").',
                $values['locale'],
            ));
        }

        try {
            new DateTimeZone($values['timezone']);
        } catch (\Exception) {
            throw new InvalidArgumentException(sprintf(
                'timezone must be a name PHP knows (got "%s").',
                $values['timezone'],
            ));
        }

        foreach (['admin_email', 'mail_from'] as $key) {
            if (false === filter_var($values[$key], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException(sprintf('%s must be an e-mail address (got "%s").', $key, $values[$key]));
            }
        }

        return $values;
    }

    /**
     * ISO 8601 in the timezone the form named, so the lock records the moment
     * the operator chose rather than the server's default.
     */
    public function timestamp(string $timezone): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($timezone)))
            ->format(DateTimeInterface::ATOM);
    }
}
