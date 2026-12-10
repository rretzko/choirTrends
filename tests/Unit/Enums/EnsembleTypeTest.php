<?php

use App\Enums\EnsembleType;

test('has Satb, Sab, SopranoAlto, TenorBass and Unknown cases in dropdown order', function () {
    expect(array_column(EnsembleType::cases(), 'value'))
        ->toBe(['Satb', 'Sab', 'SopranoAlto', 'TenorBass', 'Unknown']);
});

test('label returns correct labels', function () {
    expect(EnsembleType::Satb->label())->toBe('SATB');
    expect(EnsembleType::Sab->label())->toBe('SAB');
    expect(EnsembleType::SopranoAlto->label())->toBe('Soprano/Alto');
    expect(EnsembleType::TenorBass->label())->toBe('Tenor/Bass');
    expect(EnsembleType::Unknown->label())->toBe('Unknown');
});

test('Sab can be created from its string value', function () {
    expect(EnsembleType::from('Sab'))->toBe(EnsembleType::Sab);
    expect(EnsembleType::tryFrom('SAB'))->toBeNull();
});
