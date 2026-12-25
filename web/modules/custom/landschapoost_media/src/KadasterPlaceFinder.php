<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Finds the plaats for a GPS location, with the Kadaster's address service.
 *
 * Only the coordinates are sent: no photo, no name. Used by the presave hook
 * (document 18, 9.7).
 */
final class KadasterPlaceFinder
{
    // The "reverse" search: coordinates in, places out, nearest first.
    private const URL = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/reverse';

    public function __construct(
        private readonly ClientInterface $httpClient,   // Drupal's own web client
    ) {}

    /**
     * The plaats that contains this point, or NULL outside the Netherlands.
     *
     * @return array{place: string, municipality: string, province: string}|null
     *
     * @throws \RuntimeException
     *   When the Kadaster gives no usable answer. That is something else than
     *   "no plaats here": the caller then keeps the place it had.
     */
    public function find(float $latitude, float $longitude): ?array
    {
        // #region Ask the Kadaster
        // Short time limits, so an import never hangs on a slow service.
        try {
            $response = $this->httpClient->request('GET', self::URL, [
                'query' => [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'type' => 'woonplaats',
                    'rows' => 1,
                ],
                'connect_timeout' => 3,
                'timeout' => 5,
            ]);
            $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException | \JsonException $e) {
            throw new \RuntimeException('No answer from the Kadaster: ' . $e->getMessage(), 0, $e);
        }
        // #endregion

        // #region Is the point inside this plaats?
        $docs = $data['response']['docs'] ?? NULL;
        if (!is_array($docs)) {
            throw new \RuntimeException('Unexpected answer from the Kadaster.');
        }
        if ($docs === []) {
            return NULL;
        }
        $nearest = $docs[0];
        if (!isset($nearest['weergavenaam'], $nearest['afstand'])) {
            throw new \RuntimeException('Unexpected answer from the Kadaster.');
        }
        // "afstand" is the distance in metres; 0 = the point is inside. Just
        // across the German border the nearest Dutch plaats is not the right one.
        if ((float) $nearest['afstand'] > 0.0) {
            return NULL;
        }
        // #endregion

        // #region Split "Den Ham, Twenterand, Overijssel"
        $parts = array_map('trim', explode(',', $nearest['weergavenaam']));
        if (count($parts) !== 3) {
            throw new \RuntimeException('Unexpected place name from the Kadaster: ' . $nearest['weergavenaam']);
        }
        [$place, $municipality, $province] = $parts;

        return [
            'place' => $place,
            'municipality' => $municipality,
            'province' => $province,
        ];
        // #endregion
    }
}
