<?php

declare(strict_types=1);

namespace Chrismou\StringMint\Generator;

use Chrismou\StringMint\Alphabet\AlphabetInterface;
use Chrismou\StringMint\Alphabet\UrlSafe;
use Chrismou\StringMint\Exception\InvalidAlphabetException;
use Chrismou\StringMint\Exception\InvalidLengthException;
use Chrismou\StringMint\Exception\KeyspaceExhaustedException;
use Chrismou\StringMint\Existence\ExistenceCheckerInterface;
use Chrismou\StringMint\Keyspace;
use Chrismou\StringMint\LengthPolicy;
use Chrismou\StringMint\UniqueStringGeneratorInterface;
use InvalidArgumentException;
use Random\Randomizer;

/**
 * Generates probabilistically unique strings via CSPRNG with existence-check retries.
 *
 * Does not require a counter or persistent state. Exhaustion detection is heuristic:
 * KeyspaceExhaustedException::inferredForLength() fires after maximumAttemptsPerLength consecutive
 * collisions, which may happen on a merely crowded pool. Raising maximumAttemptsPerLength,
 * using generateWithAutoLengthIncrement(), or switching to PermutationGenerator are the mitigations.
 *
 * Candidates are built one symbol at a time, so no capacity integer is ever computed and the
 * 2^62 keyspace ceiling that binds PermutationGenerator does not limit the length here.
 * The ceiling only supplies the default escalation limit for generateWithAutoLengthIncrement()
 * when the LengthPolicy has no maximum.
 */
final readonly class RandomGenerator implements UniqueStringGeneratorInterface
{
    private Keyspace $keyspace;
    private Randomizer $resolvedRandomizer;

    /**
     * @throws InvalidArgumentException when maximumAttemptsPerLength < 1
     * @throws InvalidAlphabetException when the alphabet reports fewer than two symbols
     */
    public function __construct(
        private LengthPolicy $lengthPolicy,
        private ExistenceCheckerInterface $existenceChecker,
        private AlphabetInterface $alphabet = new UrlSafe(),
        private int $maximumAttemptsPerLength = 10,
        ?Randomizer $randomizer = null,
    ) {
        if ($maximumAttemptsPerLength < 1) {
            throw new InvalidArgumentException(
                "maximumAttemptsPerLength must be >= 1, got {$maximumAttemptsPerLength}.",
            );
        }

        $this->keyspace = new Keyspace($alphabet);
        $this->resolvedRandomizer = $randomizer ?? new Randomizer();
    }

    /**
     * Generates a unique string of exactly $length characters (default: the configured length).
     *
     * Retries up to maximumAttemptsPerLength times if a candidate already exists. Never escalates
     * to a longer length.
     *
     * @throws KeyspaceExhaustedException (inferred) after maximumAttemptsPerLength consecutive collisions
     * @throws InvalidLengthException for overrides below 1 or beyond the configured maximum
     */
    public function generate(?int $length = null): string
    {
        return $this->tryAtLength($this->lengthPolicy->resolveLength($length));
    }

    /**
     * Generates a unique string starting at $length characters, escalating to $length + 1, +2, ...
     * when maximumAttemptsPerLength consecutive collisions occur.
     *
     * Escalation stops at the configured maximum length. Without one it stops at the keyspace's
     * largest supported length (the same default as PermutationGenerator), so escalation always
     * terminates; a starting length already beyond that is attempted on its own without escalating.
     *
     * @throws KeyspaceExhaustedException when every length up to the ceiling is exhausted (inferred)
     * @throws InvalidLengthException for overrides below 1 or beyond the configured maximum
     */
    public function generateWithAutoLengthIncrement(?int $length = null): string
    {
        $startLength = $this->lengthPolicy->resolveLength($length);
        $ceiling = max($startLength, $this->lengthPolicy->escalationCeiling($this->keyspace));
        $currentLength = $startLength;

        while ($currentLength <= $ceiling) {
            try {
                return $this->tryAtLength($currentLength);
            } catch (KeyspaceExhaustedException) {
                $currentLength++;
            }
        }

        throw KeyspaceExhaustedException::forRange($startLength, $ceiling);
    }

    /**
     * Attempts to generate a unique string of $length characters, retrying up to maximumAttemptsPerLength times.
     *
     * Returns the first candidate that is neither reserved by the alphabet nor reported by the existence checker.
     * Uses Randomizer::getInt() per character position (not getBytesFromString, which is PHP 8.3+).
     *
     * @throws KeyspaceExhaustedException (inferred) after maximumAttemptsPerLength consecutive collisions
     */
    private function tryAtLength(int $length): string
    {
        $alphabetSize = $this->alphabet->size();

        for ($attempt = 0; $attempt < $this->maximumAttemptsPerLength; $attempt++) {
            $candidate = '';
            for ($i = 0; $i < $length; $i++) {
                $candidate .= $this->alphabet->characterAt(
                    $this->resolvedRandomizer->getInt(0, $alphabetSize - 1),
                );
            }

            if ($this->alphabet->isReserved($candidate)) {
                continue;
            }

            if (!$this->existenceChecker->exists($candidate)) {
                return $candidate;
            }
        }

        throw KeyspaceExhaustedException::inferredForLength($length, $this->maximumAttemptsPerLength);
    }
}
