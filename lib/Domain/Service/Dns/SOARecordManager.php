<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Domain\Service\Dns;

use Poweradmin\Domain\Service\DnsBackendProvider;
use Poweradmin\Domain\Utility\DnsHelper;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PDO;
use Poweradmin\Infrastructure\Database\TableNameService;
use Poweradmin\Infrastructure\Database\PdnsTable;

/**
 * Service class for managing SOA records
 */
class SOARecordManager implements SOARecordManagerInterface
{
    private PDO $db;
    private ConfigurationManager $config;
    private ?DnsBackendProvider $backendProvider;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param ConfigurationManager $config Configuration manager
     * @param DnsBackendProvider|null $backendProvider Optional DNS backend provider
     */
    public function __construct(PDO $db, ConfigurationManager $config, ?DnsBackendProvider $backendProvider = null)
    {
        $this->db = $db;
        $this->config = $config;
        $this->backendProvider = $backendProvider;
    }

    private function isApiBackend(): bool
    {
        return $this->backendProvider !== null && $this->backendProvider->isApiBackend();
    }

    /**
     * Get SOA record content for Zone ID
     *
     * @param int $zone_id Zone ID
     *
     * @return string SOA content
     */
    public function getSOARecord(int $zone_id): string
    {
        if ($this->isApiBackend()) {
            return $this->backendProvider->getSOARecord($zone_id);
        }

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("SELECT content FROM $records_table WHERE type = ? AND domain_id = ?");
        $stmt->execute(['SOA', $zone_id]);
        return $stmt->fetchColumn() ?: '';
    }

    /**
     * Get SOA Serial Number
     *
     * @param string $soa_rec SOA record content
     *
     * @return string|null SOA serial
     */
    public static function getSOASerial(string $soa_rec): ?string
    {
        return self::soaFields($soa_rec)[2] ?? null;
    }

    /**
     * Get Next Date
     *
     * @param string $curr_date Current date in YYYYMMDD format
     *
     * @return string Date +1 day
     */
    public static function getNextDate(string $curr_date): string
    {
        return date('Ymd', strtotime('+1 day', strtotime($curr_date)));
    }

    /**
     * Get Next Serial
     *
     * Zone transfer to zone slave(s) will occur only if the serial number
     * of the SOA RR is arithmetically greater that the previous one
     * (as defined by RFC-1982).
     *
     * The serial should be updated, unless:
     *
     * - the serial is set to "0", see http://doc.powerdns.com/types.html#id482176
     *
     * - set a fresh serial ONLY if the existing serial is lower than the current date
     *
     * - update date in serial if it reaches limit of revisions for today or do you
     * think that ritual suicide is better in such case?
     *
     * "This works unless you will require to make more than 99 changes until the new
     * date is reached - in which case perhaps ritual suicide is the best option."
     * http://www.zytrax.com/books/dns/ch9/serial.html
     *
     * @param int|string $curr_serial Current Serial No
     *
     * @return string|int Next serial number
     */
    public function getNextSerial(int|string $curr_serial): int|string
    {
        // Autoserial
        if ($curr_serial == 0) {
            return 0;
        }

        // Serial number could be a not date based
        if ($curr_serial < 1979999999) {
            return $curr_serial + 1;
        }

        // Reset the serial number, Bind was written in the early 1980s
        if ($curr_serial == 1979999999) {
            return 1;
        }

        $today = date('Ymd');

        $revision = (int)substr($curr_serial, -2);
        $ser_date = substr($curr_serial, 0, 8);

        if ($curr_serial == $today . '99') {
            return self::getNextDate($today) . '00';
        }

        if (strcmp($today, $ser_date) === 0) {
            // Current serial starts with date of today, so we need to update the revision only.
            ++$revision;
        } elseif (strcmp($today, $ser_date) <= -1) {
            // Reuse existing serial date if it's in the future
            $today = $ser_date;

            // Get next date if revision reaches maximum per day (99) limit otherwise increment the counter
            if ($revision == 99) {
                $today = self::getNextDate($today);
                $revision = "00";
            } else {
                ++$revision;
            }
        } else {
            // Current serial did not start of today, so it's either an older
            // serial, therefore set a fresh serial
            $revision = "00";
        }

        // Create new serial out of existing/updated date and revision
        $next = $today . str_pad($revision, 2, "0", STR_PAD_LEFT);

        // DNS serials are 32-bit unsigned (RFC 1982); wrap rather than hand PowerDNS a value it cannot store.
        if ((float)$next > 4294967295) {
            return 1;
        }

        // A serial whose date part is not a real date (2026119999) makes the date helper fall
        // back to the epoch; never hand out a serial that secondaries read as older.
        if (!self::isSerialAfter((int)$next, (int)$curr_serial)) {
            $bumped = (int)$curr_serial + 1;
            return $bumped > 4294967295 ? 1 : $bumped;
        }

        return $next;
    }

    /**
     * RFC 1982 serial number arithmetic: whether $candidate is greater than $current.
     */
    private static function isSerialAfter(int $candidate, int $current): bool
    {
        $diff = ($candidate - $current) & 0xFFFFFFFF;

        return $diff > 0 && $diff < 0x80000000;
    }

    /**
     * Update SOA record
     *
     * @param int $domain_id Domain ID
     * @param string $content SOA content to set
     *
     * @return boolean true if success
     */
    public function updateSOARecord(int $domain_id, string $content): bool
    {
        if ($this->isApiBackend()) {
            $zoneName = $this->backendProvider->getZoneNameById($domain_id);
            if ($zoneName === null) {
                return false;
            }
            // A serial bump rewrites the SOA, so it keeps the TTL the zone already has
            $existing = $this->backendProvider->getRecordsByZoneId($domain_id, 'SOA');
            $soa_ttl = isset($existing[0]['ttl'])
                ? (int)$existing[0]['ttl']
                : (int)$this->config->get('dns', 'ttl', 86400);
            // The zone id stays the variant; the SOA record sits at its apex name
            return $this->backendProvider->addRecord($domain_id, DnsHelper::zoneApexName($zoneName), 'SOA', $content, $soa_ttl, 0);
        }

        $tableNameService = new TableNameService($this->config);
        $records_table = $tableNameService->getTable(PdnsTable::RECORDS);

        $stmt = $this->db->prepare("UPDATE $records_table SET content = ? WHERE domain_id = ? AND type = ?");
        $stmt->execute([$content, $domain_id, 'SOA']);

        return true;
    }

    /**
     * Set SOA serial in SOA content
     *
     * @param string $soa_rec SOA record content
     * @param string $serial New serial number
     *
     * @return string Updated SOA record
     */
    public static function setSOASerial(string $soa_rec, string $serial): string
    {
        $soa = self::soaFields($soa_rec);
        $soa[2] = $serial;

        return implode(' ', $soa);
    }

    /**
     * A row written outside Poweradmin may separate the fields with tabs or several spaces.
     *
     * @return list<string>
     */
    private static function soaFields(string $soa_rec): array
    {
        return preg_split('/\s+/', trim($soa_rec)) ?: [];
    }

    /**
     * Return SOA record with incremented serial number
     *
     * @param string $soa_rec Current SOA record
     *
     * @return string Updated SOA record or empty string if input is empty
     */
    public function getUpdatedSOARecord(string $soa_rec): string
    {
        if (empty($soa_rec)) {
            return '';
        }

        $curr_serial = self::getSOASerial($soa_rec);
        $new_serial = $this->getNextSerial($curr_serial);

        if ($curr_serial != $new_serial) {
            return self::setSOASerial($soa_rec, $new_serial);
        }

        return self::setSOASerial($soa_rec, $curr_serial);
    }

    /**
     * Update SOA serial
     *
     * Increments SOA serial to next possible number. Under SOA-EDIT-API PowerDNS bumps
     * the serial for every RRset it is sent, so that is left to it when the caller has
     * just written one; otherwise (no-op save, zone comment) the SOA is sent unchanged
     * to make PowerDNS bump it, and the new serial is read back.
     *
     * @param int $domain_id Domain ID
     * @param bool $rrsetWritten Whether an RRset was written to the backend in this operation
     *
     * @return boolean true if the serial moved or the backend moved it with the write
     */
    public function updateSOASerial(int $domain_id, bool $rrsetWritten = true): bool
    {
        // The SQL backend never reports SOA-EDIT-API, nor does an API zone set to OFF
        $backendEdits = $this->isApiBackend() && $this->backendProvider->hasSoaEditApi($domain_id);
        if ($backendEdits && $rrsetWritten) {
            return true;
        }

        $soa_rec = $this->getSOARecord($domain_id);
        if ($soa_rec == null) {
            return false;
        }

        $curr_serial = self::getSOASerial($soa_rec);

        if ($backendEdits) {
            if (!$this->updateSOARecord($domain_id, $soa_rec)) {
                return false;
            }

            return self::getSOASerial($this->getSOARecord($domain_id)) !== $curr_serial;
        }

        $new_serial = $this->getNextSerial($curr_serial);

        if ($curr_serial != $new_serial) {
            $soa_rec = self::setSOASerial($soa_rec, $new_serial);
            return $this->updateSOARecord($domain_id, $soa_rec);
        }

        return true;
    }
}
