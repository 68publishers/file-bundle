<?php

declare(strict_types=1);

namespace SixtyEightPublishers\FileBundle\Control;

use Nette\Utils\Random;
use Nette\Http\SessionSection;
use Nette\Application\UI\BadSignalException;

/**
 * Signals that change something (upload, actions with files, sorting) are protected against CSRF:
 * the links of the signals carry a token, a signal without a valid token is rejected.
 * The token is an HMAC of the unique ID of the component and the signal, the key is random and stored in the session,
 * so a page of another (or a sibling) site can't call the signals in the name of a signed-in user.
 */
trait SecuredSignalsTrait
{
	/**
	 * @return string[]
	 */
	abstract protected function getSecuredSignals(): array;

	/**
	 * {@inheritdoc}
	 */
	public function link(string $destination, $args = []): string
	{
		$args = func_num_args() < 3 && is_array($args) ? $args : array_slice(func_get_args(), 1);
		[$destination, $args] = $this->addSignalToken($destination, $args);

		return parent::link($destination, $args);
	}

	/**
	 * {@inheritdoc}
	 */
	public function signalReceived(string $signal): void
	{
		if ($this->isSecuredSignal($signal)) {
			$token = $this->getParameter('_sec');

			if (!is_string($token) || !hash_equals($this->createSignalToken($signal), $token)) {
				throw new BadSignalException(sprintf(
					'Invalid security token for the signal "%s" of %s.',
					$signal,
					static::class
				));
			}
		}

		parent::signalReceived($signal);
	}

	private function createSignalToken(string $signal): string
	{
		$section = $this->getPresenter()->getSession('SixtyEightPublishers.FileBundle.SecuredSignals');
		assert($section instanceof SessionSection);
		$key = $section->get('key');

		if (!is_string($key)) {
			$key = Random::generate(32);
			$section->set('key', $key);
		}

		$hash = hash_hmac('sha256', static::class . '|' . $this->getUniqueId() . '|' . strtolower($signal), $key, TRUE);

		return rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
	}

	/**
	 * Adds the token to the arguments of a link to an own secured signal.
	 * A query in the destination (`signal!?arg=1`) replaces the arguments in Nette, so it is moved into the arguments.
	 *
	 * @param array<string|int, mixed> $args
	 *
	 * @return array{string, array<string|int, mixed>}
	 */
	private function addSignalToken(string $destination, array $args): array
	{
		$signal = $this->resolveOwnSignal($destination);

		if (NULL === $signal || !$this->isSecuredSignal($signal)) {
			return [$destination, $args];
		}

		if (1 === preg_match('~^([^?#]*)\?([^#]*)(#.*)?$~', $destination, $matches)) {
			parse_str($matches[2], $args);
			$destination = $matches[1] . ($matches[3] ?? '');
		}

		$args['_sec'] = $this->createSignalToken($signal);

		return [$destination, $args];
	}

	/**
	 * Handlers are methods, PHP resolves `handleDoAction()` also for the signal `doaction`: compare case-insensitively.
	 */
	private function isSecuredSignal(string $signal): bool
	{
		return in_array(strtolower($signal), array_map('strtolower', $this->getSecuredSignals()), TRUE);
	}

	/**
	 * A signal of this component, not of a child (`child:signal`). In a component, every destination is a signal,
	 * with or without `!`, also in the forms `//signal!`, `signal!?arg=1` and `signal!#fragment` (as Nette parses them).
	 */
	private function resolveOwnSignal(string $destination): ?string
	{
		if (1 !== preg_match('~^(?://)?([^!?#]+)!?(?:\?[^#]*)?(?:#.*)?$~', $destination, $matches) || FALSE !== strpbrk($matches[1], ':-')) {
			return NULL;
		}

		return $matches[1];
	}
}
