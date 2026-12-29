#!/usr/bin/env php
<?php

declare(strict_types=1);

use Flow\ETL\Values\Join\JoinType;
use Http\Client\Curl\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{RequestInterface, ResponseInterface};

use function Flow\ETL\Adapter\Http\from_static_http_requests;
use function Flow\ETL\Adapter\JSON\{from_json, to_json};
use function Flow\ETL\DSL\{
    concat,
    data_frame,
    date_schema,
    from_all,
    from_array,
    join_on,
    lit,
    overwrite,
    ref,
    schema,
    str_schema,
    structure_schema
};
use function Flow\Types\DSL\{type_date, type_list, type_string, type_structure};

require __DIR__ . '/../vendor/autoload.php';

const DATASET_PATH = __DIR__ . '/../../../src/calendar-holidays/src/Aeon/Calendar/Holidays/data/regional/google_calendar';
const CALENDARS_URI = 'https://www.googleapis.com/calendar/v3/calendars/';

$apiKey = getenv('GOOGLE_API_KEY');

if (!is_string($apiKey) || $apiKey === '') {
    fwrite(STDERR, "Pass the Google API key through the GOOGLE_API_KEY environment variable.\n");

    exit(1);
}

$outputPath = getopt('', ['path:'])['path'] ?? DATASET_PATH;
$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$year = (int) $today->format('Y');

$eventsQuery = http_build_query([
    'singleEvents' => 'true',
    'maxResults' => 2500,
    'timeMin' => sprintf('%d-01-01T00:00:00Z', $year - 1),
    'timeMax' => sprintf('%d-01-01T00:00:00Z', $year + 2),
]);

$calendars = data_frame()
    ->read(from_json(__DIR__ . '/../resources/countries.json'))
    ->filter(ref('googleHolidaysCalendarId')->isNotNull())
    ->withColumn('calendar_id', ref('googleHolidaysCalendarId')->strReplace('{{ locale }}', 'en'))
    ->withColumn(
        'calendar_uri',
        concat(lit(CALENDARS_URI), ref('calendar_id')->call(lit('rawurlencode'), type_string()), lit('/events?' . $eventsQuery)),
    )
    ->withColumn('country_code', ref('countryCode')->upper())
    ->select('calendar_uri', 'country_code');

$psr17Factory = new Psr17Factory();

$requests = static function () use ($calendars, $psr17Factory, $apiKey) : Generator {
    foreach ($calendars->select('calendar_uri')->dropDuplicates('calendar_uri')->getEachAsArray() as $calendar) {
        yield $psr17Factory->createRequest('GET', $calendar['calendar_uri'])->withHeader('X-Goog-Api-Key', $apiKey);
    }
};

$failOnError = static function (RequestInterface $request, ResponseInterface $response) : void {
    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException(sprintf('%s responded with %d: %s', $request->getUri(), $response->getStatusCode(), $response->getBody()));
    }
};

$holidaySchema = schema(str_schema('country_code'), date_schema('date'), str_schema('name'));

$storedHolidays = data_frame()
    ->read(from_json(DATASET_PATH . '/country_code=*/holidays.json')->withSchema($holidaySchema))
    ->filter(ref('date')->lessThan(lit($today)));

$googleHolidays = data_frame()
    ->read(
        from_static_http_requests(new Client($psr17Factory, $psr17Factory), $requests())
            ->withPostRequest($failOnError)
            ->withSchema(schema(
                str_schema('request_uri'),
                structure_schema('response_body', type_structure([
                    'items' => type_list(type_structure([
                        'summary' => type_string(),
                        'start' => type_structure(['date' => type_date()]),
                    ])),
                ])),
            )),
    )
    ->join($calendars, join_on(['request_uri' => 'calendar_uri']), JoinType::inner)
    ->withColumn('event', ref('response_body')->arrayGet('items')->expand())
    ->withColumn('date', ref('event')->arrayGet('start.date'))
    ->withColumn('name', ref('event')->arrayGet('summary'))
    ->select('country_code', 'date', 'name');

data_frame()
    ->read(from_all(
        from_array($storedHolidays->getEachAsArray(), $holidaySchema),
        from_array($googleHolidays->getEachAsArray(), $holidaySchema),
    ))
    ->dropDuplicates('country_code', 'date', 'name')
    ->sortBy([ref('country_code'), ref('date'), ref('name')])
    ->write(
        to_json($outputPath . '/holidays.json')
            ->partitionBy('country_code', writeColumns: true)
            ->saveMode(overwrite()),
    )
    ->run();
