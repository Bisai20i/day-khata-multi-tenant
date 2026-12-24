<?php

namespace App\Support;

use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * Renders a rupee amount as Nepali words for the Nepali sales bill, the
 * counterpart of AmountInWords:
 *
 * "रुपैयाँ एक लाख तेइस हजार चार सय छपन्न र पचास पैसा मात्र"
 *
 * Every digit is taken from `Money::toString()` (always exactly two decimals,
 * never a float), so the words can never disagree with the printed figure.
 */
final class NepaliAmountInWords
{
    /**
     * Words for 0 to 99. Nepali numbers below a hundred are irregular, so each
     * one is listed rather than built from tens and ones.
     *
     * @var list<string>
     */
    private const BELOW_HUNDRED = [
        'शून्य', 'एक', 'दुई', 'तीन', 'चार', 'पाँच', 'छ', 'सात', 'आठ', 'नौ',
        'दश', 'एघार', 'बाह्र', 'तेह्र', 'चौध', 'पन्ध्र', 'सोह्र', 'सत्र', 'अठार', 'उन्नाइस',
        'बीस', 'एक्काइस', 'बाइस', 'तेइस', 'चौबीस', 'पच्चीस', 'छब्बीस', 'सत्ताइस', 'अट्ठाइस', 'उनन्तीस',
        'तीस', 'एकतीस', 'बत्तीस', 'तेत्तीस', 'चौँतीस', 'पैँतीस', 'छत्तीस', 'सैँतीस', 'अठतीस', 'उनन्चालीस',
        'चालीस', 'एकचालीस', 'बयालीस', 'त्रिचालीस', 'चवालीस', 'पैँतालीस', 'छयालीस', 'सतचालीस', 'अठचालीस', 'उनन्चास',
        'पचास', 'एकाउन्न', 'बाउन्न', 'त्रिपन्न', 'चवन्न', 'पचपन्न', 'छपन्न', 'सन्ताउन्न', 'अन्ठाउन्न', 'उनन्साठी',
        'साठी', 'एकसट्ठी', 'बयसट्ठी', 'त्रिसट्ठी', 'चौँसट्ठी', 'पैँसट्ठी', 'छयसट्ठी', 'सतसट्ठी', 'अठसट्ठी', 'उनन्सत्तरी',
        'सत्तरी', 'एकहत्तर', 'बहत्तर', 'त्रिहत्तर', 'चौहत्तर', 'पचहत्तर', 'छयहत्तर', 'सतहत्तर', 'अठहत्तर', 'उनासी',
        'असी', 'एकासी', 'बयासी', 'त्रियासी', 'चौरासी', 'पचासी', 'छयासी', 'सतासी', 'अठासी', 'उनान्नब्बे',
        'नब्बे', 'एकानब्बे', 'बयानब्बे', 'त्रियानब्बे', 'चौरानब्बे', 'पन्चानब्बे', 'छयानब्बे', 'सन्तानब्बे', 'अन्ठानब्बे', 'उनान्सय',
    ];

    /**
     * The groups, largest first. Each entry is the group's value and the word
     * that follows it.
     *
     * @var list<array{0: int, 1: string}>
     */
    private const GROUPS = [
        [1000000000, 'अरब'],
        [10000000, 'करोड'],
        [100000, 'लाख'],
        [1000, 'हजार'],
        [100, 'सय'],
    ];

    /** Same limit as AmountInWords: beyond it integer arithmetic stops being exact. */
    private const MAX_RUPEE_DIGITS = 15;

    public static function rupees(Money $amount): string
    {
        [$rupeeDigits, $paisaDigits] = explode('.', $amount->abs()->toString());

        if (strlen($rupeeDigits) > self::MAX_RUPEE_DIGITS) {
            throw new InvalidArgumentException(
                'Amount '.$amount->toString().' is too large to spell out (more than '.self::MAX_RUPEE_DIGITS.' rupee digits).'
            );
        }

        $paisa = (int) $paisaDigits;
        $words = 'रुपैयाँ '.self::wholeNumberWords((int) $rupeeDigits);

        if ($paisa > 0) {
            $words .= ' र '.self::wholeNumberWords($paisa).' पैसा';
        }

        $words .= ' मात्र';

        return $amount->isNegative() ? 'ऋणात्मक '.$words : $words;
    }

    /**
     * Words for a whole number. The arab group recurses, so anything above 99
     * arab keeps counting in arabs.
     */
    private static function wholeNumberWords(int $number): string
    {
        foreach (self::GROUPS as [$groupValue, $groupWord]) {
            if ($number < $groupValue) {
                continue;
            }

            $remainder = $number % $groupValue;
            $words = self::wholeNumberWords(intdiv($number, $groupValue)).' '.$groupWord;

            return $remainder === 0 ? $words : $words.' '.self::wholeNumberWords($remainder);
        }

        return self::BELOW_HUNDRED[$number];
    }
}
