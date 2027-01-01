<?php

declare(strict_types=1);

/*
 * Published dates shown on the Sunday rota (#1599). Nothing here is guessed: a year goes in only once
 * it is published, and a rota term with an unknown end can't be chosen until it is.
 */
return [

    /*
     * Kent County Council's dates for community and voluntary controlled schools, a planning guide
     * only, as other schools set their own. Each year is its six terms, first and last school day.
     * Covers 2026/27 and 2027/28. The council had not published 2028/29 on 31 December 2026.
     *
     * To add a year: open the page below, copy its six terms from the council's own PDF, and run
     * tests/Feature/Rota/SchoolCalendarDataTest.php. The council has no machine-readable copy.
     *
     * Read on 31 December 2026, through a search engine's copy of the council's PDFs:
     * https://www.kent.gov.uk/__data/assets/pdf_file/0007/196504/Kent-term-dates-2026-27.pdf
     * https://www.kent.gov.uk/__data/assets/pdf_file/0003/196509/Kent-term-dates-2027-28.pdf
     */
    'kent' => [
        'source' => 'https://www.kent.gov.uk/education-and-children/schools/term-dates',
        'years' => [
            '2026/27' => [
                ['2026-09-01', '2026-10-23'],
                ['2026-11-02', '2026-12-18'],
                ['2027-01-04', '2027-02-12'],
                ['2027-02-22', '2027-03-25'],
                ['2027-04-12', '2027-05-28'],
                ['2027-06-07', '2027-07-21'],
            ],
            '2027/28' => [
                ['2027-09-01', '2027-10-22'],
                ['2027-11-01', '2027-12-17'],
                ['2028-01-04', '2028-02-11'],
                ['2028-02-21', '2028-03-31'],
                ['2028-04-18', '2028-05-26'],
                ['2028-06-05', '2028-07-21'],
            ],
        ],
    ],

    /*
     * England and Wales bank holidays, substitute days included, in whole years. To refresh the file,
     * run `artisan rota:refresh-bank-holidays` in a local checkout and commit what it changes.
     */
    'bank_holidays' => [
        'source' => 'https://www.gov.uk/bank-holidays.json',
        'path' => resource_path('bank-holidays.json'),
    ],

];
