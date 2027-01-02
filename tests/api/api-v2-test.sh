#!/bin/bash

##############################################################################
# Poweradmin API v2 Test Suite
# Comprehensive testing for API v2 endpoints
# Tests: RRSets, PTR auto-creation, Bulk operations, Master port syntax, Groups, Metadata, Users,
#        limited-user permission gates (identity matrix, basic auth)
##############################################################################

set -euo pipefail

# Script directory
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Configuration
# Default to MySQL config for devcontainer testing
CONFIG_FILE="${CONFIG_FILE:-${SCRIPT_DIR}/.env.api-test.mysql}"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
PURPLE='\033[0;35m'
CYAN='\033[0;36m'
NC='\033[0m' # No Color

# Test counters
TOTAL_TESTS=0
PASSED_TESTS=0
FAILED_TESTS=0
SKIPPED_TESTS=0

# Stored IDs
TEST_ZONE_ID=""
TEST_RECORD_ID=""
TEST_SLAVE_ZONE_ID=""
TEST_REVERSE_ZONE_ID=""
TEST_GROUP_ID=""
TEST_USER_ID=""
TEST_ZONE_TEMPLATE_ID=""
TEST_ZONE_TEMPLATE_RECORD_ID=""
TEST_OWNER_ZONE_ID=""
TEST_OWNER_USER_ID=""
ADMIN_USER_ID=""
CREATED_REVERSE_ZONE=false

##############################################################################
# Utility Functions
##############################################################################

print_header() {
    echo -e "${BLUE}================================${NC}"
    echo -e "${BLUE}$1${NC}"
    echo -e "${BLUE}================================${NC}"
}

print_section() {
    echo -e "\n${PURPLE}--- $1 ---${NC}"
}

print_test() {
    echo -e "${CYAN}Testing: $1${NC}"
}

print_pass() {
    echo -e "${GREEN}✓ PASS: $1${NC}"
    PASSED_TESTS=$((PASSED_TESTS + 1))
}

print_fail() {
    echo -e "${RED}✗ FAIL: $1${NC}"
    FAILED_TESTS=$((FAILED_TESTS + 1))
}

# A skip is for a feature the instance does not offer (disabled, unsupported
# by PowerDNS) or a runner without the tools a test needs. Never use it to
# hide a failure. Counts toward the total so passed+failed+skipped adds up.
skip() {
    increment_test
    skip_counted "$1"
}

# For callers that already called increment_test for the test being skipped.
skip_counted() {
    echo -e "${YELLOW}- SKIP: $1${NC}"
    SKIPPED_TESTS=$((SKIPPED_TESTS + 1))
}

print_info() {
    echo -e "${YELLOW}INFO: $1${NC}"
}

increment_test() {
    TOTAL_TESTS=$((TOTAL_TESTS + 1))
}

##############################################################################
# Configuration Loading
##############################################################################

load_config() {
    if [[ ! -f "$CONFIG_FILE" ]]; then
        echo -e "${RED}Config file not found: $CONFIG_FILE${NC}"
        echo "Please copy .env.api-test.example to .env.api-test and configure it"
        exit 1
    fi

    # Source the config file
    source "$CONFIG_FILE"

    # Validate required variables
    if [[ -z "${API_BASE_URL:-}" ]] || [[ -z "${API_KEY:-}" ]]; then
        echo -e "${RED}Missing required configuration: API_BASE_URL or API_KEY${NC}"
        exit 1
    fi

    print_info "Using API Base URL: $API_BASE_URL"
}

##############################################################################
# API Request Functions
##############################################################################

# Zones created through POST /zones, as "id name" pairs, removed by the exit trap. A SQL-mode and
# an API-mode instance can share one PowerDNS backend, and a zone one of them leaves behind makes
# the next run 409 on the same name.
CREATED_ZONES=()

track_created_zone() {
    local name="$1" body="$2" id
    id=$(echo "$body" | jq -r '.data.zone_id // empty' 2>/dev/null) || true
    if [[ -n "$id" && -n "$name" ]]; then
        CREATED_ZONES+=("$id $name")
    fi
    return 0
}

delete_created_zones() {
    local entry id name current
    for entry in ${CREATED_ZONES[@]+"${CREATED_ZONES[@]}"}; do
        id="${entry%% *}"
        name="${entry#* }"
        # Only delete while the id still names the zone this run created
        current=$(curl -s --max-time 10 -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
            "${API_BASE_URL}/api/v2/zones/${id}" 2>/dev/null | jq -r '.data.zone.name // empty' 2>/dev/null) || true
        if [[ "${current%.}" == "${name%.}" ]]; then
            curl -s --max-time 10 -X DELETE -H "X-API-Key: $API_KEY" \
                "${API_BASE_URL}/api/v2/zones/${id}" >/dev/null 2>&1 || true
        fi
    done
    return 0
}

api_request_v2() {
    local method="$1"
    local endpoint="$2"
    local data="${3:-}"
    local expected_status="${4:-200}"
    local description="${5:-API v2 request}"

    increment_test
    print_test "$description"

    local curl_opts=(
        -s
        -w "\n%{http_code}"
        -H "X-API-Key: $API_KEY"
        -H "Content-Type: application/json"
        -H "Accept: application/json"
        --max-time 30
    )
    if [[ -n "${6:-}" ]]; then
        curl_opts+=(-H "If-Match: $6")
    fi
    # curl -X HEAD waits for a body a HEAD response never sends; --head reads headers only.
    if [[ "$method" == "HEAD" ]]; then
        curl_opts+=(--head)
    else
        curl_opts+=(-X "$method")
    fi

    if [[ -n "$data" ]]; then
        curl_opts+=(-d "$data")
    fi

    local url="${API_BASE_URL}/api/v2${endpoint}"
    local response
    local http_code

    response=$(curl "${curl_opts[@]}" "$url")

    # Extract HTTP code from last line
    http_code=$(echo "$response" | tail -1)
    body=$(echo "$response" | sed '$d')

    # Store response
    LAST_RESPONSE_BODY="$body"
    LAST_RESPONSE_CODE="$http_code"

    if [[ "$method" == "POST" && "$endpoint" == "/zones" && "$http_code" == "201" ]]; then
        track_created_zone "$(echo "$data" | jq -r '.name // empty' 2>/dev/null)" "$body"
    fi

    if [[ "$http_code" -eq "$expected_status" ]]; then
        print_pass "$description (HTTP $http_code)"
        return 0
    else
        print_fail "$description - Expected $expected_status, got $http_code"
        echo "Response: $body"
        return 1
    fi
}

extract_json_field() {
    local json="$1"
    local field="$2"
    echo "$json" | grep -o "\"$field\":[^,}]*" | head -1 | sed 's/.*://; s/"//g; s/ //g' || true
}

# Ids differ per database backend, so resolve the admin user instead of assuming id 1
resolve_admin_user_id() {
    ADMIN_USER_ID=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r '.data.users[]? | select(.username == "admin") | .user_id' 2>/dev/null || true)
    if [[ -n "$ADMIN_USER_ID" ]]; then
        print_info "Resolved admin user ID: $ADMIN_USER_ID"
    else
        print_fail "Could not resolve the admin user ID from /api/v2/users"
        exit 1
    fi
}

# Assert a jq expression evaluates to expected value
assert_json() {
    local description="$1"
    local json="$2"
    local jq_expr="$3"
    local expected="$4"

    increment_test
    local actual
    actual=$(echo "$json" | jq -r "$jq_expr" 2>/dev/null)

    if [[ "$actual" == "$expected" ]]; then
        print_pass "$description"
    else
        print_fail "$description - Expected '$expected', got '$actual'"
    fi
}

# Assert a jq expression returns non-null/non-empty
assert_json_exists() {
    local description="$1"
    local json="$2"
    local jq_expr="$3"

    increment_test
    local actual
    actual=$(echo "$json" | jq -r "$jq_expr" 2>/dev/null)

    if [[ -n "$actual" ]] && [[ "$actual" != "null" ]]; then
        print_pass "$description"
    else
        print_fail "$description - Field not found or null"
    fi
}

##############################################################################
# Test: RRSet Endpoints
##############################################################################

test_rrsets() {
    print_section "RRSet Management Tests"

    # Prerequisites: Create test zone
    print_info "Creating test zone for RRSet tests..."
    local zone_data='{"name":"rrset-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create test zone"; then
        TEST_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $TEST_ZONE_ID"
    else
        print_fail "Failed to create test zone - skipping RRSet tests"
        return 1
    fi

    # Test 1: Create RRSet with multiple records
    local rrset_data='{
        "name": "www",
        "type": "A",
        "ttl": 3600,
        "records": [
            {"content": "192.0.2.1", "disabled": false},
            {"content": "192.0.2.2", "disabled": false},
            {"content": "192.0.2.3", "disabled": false}
        ]
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$rrset_data" 200 "Create RRSet with 3 A records"

    # Verify PUT returns full rrset data
    assert_json_exists "RRSet PUT returns rrset name" "$LAST_RESPONSE_BODY" '.data.rrset.name'
    assert_json_exists "RRSet PUT returns rrset records" "$LAST_RESPONSE_BODY" '.data.rrset.records'

    # Test 2: Get all RRSets
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets" "" 200 "List all RRSets in zone"

    # Verify list response wrapping
    assert_json_exists "RRSet list wrapped in data.rrsets" "$LAST_RESPONSE_BODY" '.data.rrsets'

    # Test 3: Get specific RRSet
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets/www/A" "" 200 "Get specific RRSet (www/A)"

    # Verify single response wrapping
    assert_json_exists "RRSet GET wrapped in data.rrset" "$LAST_RESPONSE_BODY" '.data.rrset.name'

    # Test 4: Verify RRSet contains 3 records
    # Verify record count using jq
    increment_test
    local record_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.rrset.records | length' 2>/dev/null)
    if [[ "$record_count" -eq 3 ]]; then
        print_pass "RRSet contains exactly 3 records"
    else
        print_fail "RRSet should contain 3 records, found $record_count"
    fi

    local preview='{"dry_run":true,"name":"www","type":"A","ttl":3600,"records":[{"content":"192.0.2.1"},{"content":"192.0.2.9"}]}'
    local method
    for method in POST PUT PATCH; do
        api_request_v2 "$method" "/zones/$TEST_ZONE_ID/rrsets" "$preview" 200 "Preview RRSet replacement with $method"
        assert_json "Preview flag" "$LAST_RESPONSE_BODY" '.data.dry_run' "true"
        assert_json "Added record" "$LAST_RESPONSE_BODY" '.data.changes.added[0].content' "192.0.2.9"
        assert_json "Removed records" "$LAST_RESPONSE_BODY" '.data.changes.removed | length' "2"
        assert_json "Unchanged record" "$LAST_RESPONSE_BODY" '.data.changes.unchanged[0].content' "192.0.2.1"
        api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets/www/A" "" 200 "Read the RRSet after preview"
        assert_json "Preview left all records intact" "$LAST_RESPONSE_BODY" '.data.rrset.records | map(.content) | sort | join(",")' "192.0.2.1,192.0.2.2,192.0.2.3"
    done

    # Test 5: Update RRSet (replace with 2 records)
    local rrset_update='{
        "name": "www",
        "type": "A",
        "ttl": 7200,
        "records": [
            {"content": "192.0.2.10", "disabled": false},
            {"content": "192.0.2.20", "disabled": false}
        ]
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$rrset_update" 200 "Update RRSet (replace 3 with 2 records)"

    # Test 6: Verify update
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets/www/A" "" 200 "Verify RRSet update"

    # Verify updated record count
    increment_test
    local updated_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.rrset.records | length' 2>/dev/null)
    if [[ "$updated_count" -eq 2 ]]; then
        print_pass "RRSet correctly updated to 2 records"
    else
        print_fail "RRSet should contain 2 records after update, found $updated_count"
    fi

    # Test 7: Create another RRSet (AAAA)
    local rrset_aaaa='{
        "name": "www",
        "type": "AAAA",
        "ttl": 3600,
        "records": [
            {"content": "2001:db8::1", "disabled": false}
        ]
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$rrset_aaaa" 200 "Create AAAA RRSet"

    # Test 8: Filter RRSets by type
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets?type=A" "" 200 "Filter RRSets by type (A)"

    # Test 9: Delete specific RRSet
    api_request_v2 "DELETE" "/zones/$TEST_ZONE_ID/rrsets/www/AAAA" "" 204 "Delete AAAA RRSet"

    # Test 10: Verify deletion
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/rrsets/www/AAAA" "" 404 "Verify RRSet deleted"

    # Test 11: Delete non-existent RRSet
    api_request_v2 "DELETE" "/zones/$TEST_ZONE_ID/rrsets/nonexistent/A" "" 404 "Delete non-existent RRSet returns 404"
    api_request_v2 "DELETE" "/zones/$TEST_ZONE_ID/rrsets/www/AAAAA" "" 400 "Delete with an unknown record type returns 400"
    assert_json "Unknown type answers like create and replace" "$LAST_RESPONSE_BODY" '.message' "Invalid record type."

    # Test 12: Invalid RRSet creation (empty records)
    local invalid_rrset='{"name":"invalid","type":"A","ttl":3600,"records":[]}'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$invalid_rrset" 400 "Reject RRSet with empty records"

    # Test 13: Invalid RRSet creation (invalid IP)
    local invalid_ip='{"name":"bad","type":"A","ttl":3600,"records":[{"content":"999.999.999.999"}]}'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$invalid_ip" 400 "Reject RRSet with invalid IP"

    # Test 14: Zone apex RRSet (@)
    local apex_rrset='{
        "name": "@",
        "type": "A",
        "ttl": 3600,
        "records": [
            {"content": "192.0.2.100", "disabled": false}
        ]
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/rrsets" "$apex_rrset" 200 "Create zone apex RRSet (@)"

    test_rrset_if_match "$TEST_ZONE_ID"
    print_info "RRSet tests completed"
}

rrset_etag() {
    curl -fsS --max-time 30 -H "X-API-Key: $API_KEY" -D - -o /dev/null "$API_BASE_URL/api/v2$1" |
        awk 'tolower($1) == "etag:" {sub(/\r$/, "", $2); print $2}'
}

test_rrset_if_match() {
    local base="/zones/$1" original current id
    local first='{"name":"version","type":"A","content":"192.0.2.41","ttl":300}'
    local sibling='{"name":"version","type":"A","content":"192.0.2.42","ttl":300}'
    local replacement='{"name":"version","type":"A","ttl":300,"records":[{"content":"192.0.2.43"}]}'

    api_request_v2 "POST" "$base/records" "$first" 201 "Create a versioned record"
    id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.record.id')
    original=$(rrset_etag "$base/records/$id")
    increment_test
    if [[ -n "$original" && "$original" == "$(rrset_etag "$base/rrsets/version/A")" ]]; then
        print_pass "Record and RRSet share a tag"
    else
        print_fail "Missing or inconsistent record and RRSet tags"
        return 1
    fi

    api_request_v2 "POST" "$base/records" "$sibling" 201 "Add a sibling with the current tag" "$original"
    current=$(rrset_etag "$base/rrsets/version/A")
    api_request_v2 "PUT" "$base/records/$id" '{"content":"192.0.2.44"}' 412 "Refuse a stale record edit" "$original"
    api_request_v2 "DELETE" "$base/records/$id" "" 412 "Refuse a stale record deletion" "$original"
    api_request_v2 "PUT" "$base/rrsets" "$replacement" 412 "Refuse a stale RRSet replacement" "$original"
    api_request_v2 "DELETE" "$base/rrsets/version/A" "" 412 "Refuse a stale RRSet deletion" "$original"
    api_request_v2 "GET" "$base/rrsets/version/A" "" 200 "Verify both records survived"
    assert_json "Stale writes changed nothing" "$LAST_RESPONSE_BODY" '.data.rrset.records | map(.content) | sort | join(",")' "192.0.2.41,192.0.2.42"
    api_request_v2 "PATCH" "$base/rrsets" "$replacement" 200 "Replace using the current tag" "$current"
    api_request_v2 "DELETE" "$base/rrsets/version/A" "" 204 "Delete an existing set" "*"
    api_request_v2 "PUT" "$base/rrsets" "$replacement" 412 "Do not recreate a missing set" "*"

    api_request_v2 "POST" "$base/records/bulk" '{"operations":[{"action":"create","name":"bulk-if-match","type":"A","content":"192.0.2.45","ttl":300}]}' 400 "Reject If-Match on bulk operations" "*"
    api_request_v2 "GET" "$base/rrsets/bulk-if-match/A" "" 404 "Refused bulk request wrote no records"
}

##############################################################################
# Test: Record and RRSet Listing (filter, sort, paging)
##############################################################################

test_record_listing() {
    print_section "Record and RRSet Listing Tests (filter, sort, paging)"

    local zone_id
    if api_request_v2 "POST" "/zones" '{"name":"listing-test.example.com","type":"MASTER"}' 201 "Create zone for listing tests"; then
        zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    else
        print_fail "Failed to create zone - skipping listing tests"
        return 1
    fi

    api_request_v2 "PUT" "/zones/${zone_id}/rrsets" '{"name":"www","type":"A","ttl":3600,"records":[{"content":"192.0.2.1","disabled":false},{"content":"192.0.2.2","disabled":false}]}' 200 "Create www A RRSet"
    api_request_v2 "PUT" "/zones/${zone_id}/rrsets" '{"name":"mail","type":"A","ttl":300,"records":[{"content":"198.51.100.7","disabled":false}]}' 200 "Create mail A RRSet"
    api_request_v2 "PUT" "/zones/${zone_id}/rrsets" '{"name":"api","type":"AAAA","ttl":600,"records":[{"content":"2001:db8::10","disabled":false}]}' 200 "Create api AAAA RRSet"

    local base="/zones/${zone_id}"

    # Without per_page nothing changes: no pagination object
    api_request_v2 "GET" "${base}/records" "" 200 "List records without paging"
    assert_json "No pagination without per_page" "$LAST_RESPONSE_BODY" 'has("pagination")' "false"

    # Substring filters, case-insensitive
    api_request_v2 "GET" "${base}/records?name=WWW" "" 200 "Filter records by name"
    assert_json "Name filter keeps the two www records" "$LAST_RESPONSE_BODY" '.data.records | length' "2"
    api_request_v2 "GET" "${base}/records?content=db8" "" 200 "Filter records by content"
    assert_json "Content filter finds the AAAA record" "$LAST_RESPONSE_BODY" '.data.records | map(.type) | unique | join(",")' "AAAA"
    api_request_v2 "GET" "${base}/records?q=MAIL" "" 200 "Filter records with q on the name"
    assert_json "q finds the mail record by name" "$LAST_RESPONSE_BODY" '.data.records | map(.content) | join(",")' "198.51.100.7"
    api_request_v2 "GET" "${base}/records?q=db8" "" 200 "Filter records with q on the content"
    assert_json "q finds the AAAA record by content" "$LAST_RESPONSE_BODY" '.data.records | map(.type) | unique | join(",")' "AAAA"

    # Sorting
    api_request_v2 "GET" "${base}/records?type=A&sort=ttl,content:desc" "" 200 "Sort A records by ttl, content desc"
    assert_json "Sorted by ttl, then content descending" "$LAST_RESPONSE_BODY" '.data.records | map(.content) | join(",")' "198.51.100.7,192.0.2.2,192.0.2.1"
    api_request_v2 "GET" "${base}/records?sort=owner" "" 400 "Reject unknown record sort field"
    api_request_v2 "GET" "${base}/records?sort=name:up" "" 400 "Reject unknown sort direction"
    api_request_v2 "GET" "${base}/records?type%5B%5D=A" "" 400 "Reject a filter sent as an array"
    assert_json "Array parameter is named" "$LAST_RESPONSE_BODY" '.message' "Query parameter 'type' must be a single value"
    api_request_v2 "GET" "${base}/records?page%5B%5D=x" "" 400 "Reject page sent as an array"

    # Paging after filter and sort
    api_request_v2 "GET" "${base}/records?type=A&sort=content&per_page=2&page=2" "" 200 "Second page of A records"
    assert_json "Second page holds the last A record" "$LAST_RESPONSE_BODY" '.data.records | map(.content) | join(",")' "198.51.100.7"
    assert_json "Pagination total counts the filtered records" "$LAST_RESPONSE_BODY" '.pagination.total' "3"
    assert_json "Pagination last_page" "$LAST_RESPONSE_BODY" '.pagination.last_page' "2"
    assert_json "Pagination current_page" "$LAST_RESPONSE_BODY" '.pagination.current_page' "2"
    api_request_v2 "GET" "${base}/records?per_page=2&page=99999999999999999999" "" 200 "A huge page number is an empty page"
    assert_json "Huge page holds no records" "$LAST_RESPONSE_BODY" '.data.records | length' "0"

    # RRSets
    api_request_v2 "GET" "${base}/rrsets?content=192.0.2.2" "" 200 "Filter RRSets by member content"
    assert_json "Content filter keeps the whole www RRSet" "$LAST_RESPONSE_BODY" '[.data.rrsets[] | select(.type == "A") | .records | length] | join(",")' "2"
    api_request_v2 "GET" "${base}/rrsets?q=198.51" "" 200 "Filter RRSets with q on the content"
    assert_json "q keeps only the mail RRSet" "$LAST_RESPONSE_BODY" '[.data.rrsets[].records[].content] | join(",")' "198.51.100.7"
    api_request_v2 "GET" "${base}/rrsets?type=A&sort=ttl:desc&per_page=1" "" 200 "First page of A RRSets by ttl desc"
    assert_json "Highest TTL first" "$LAST_RESPONSE_BODY" '.data.rrsets[0].ttl' "3600"
    assert_json "RRSet pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    api_request_v2 "GET" "${base}/rrsets?sort=content" "" 400 "Reject unknown RRSet sort field"

    # Record comment: returned on every record shape and filterable (added last, the counts above stay)
    api_request_v2 "POST" "${base}/records" '{"name":"note","type":"TXT","content":"hello","ttl":300,"comment":"owned by the api test"}' 201 "Create a record with a comment"
    assert_json "POST returns the comment" "$LAST_RESPONSE_BODY" '.data.record.comment' "owned by the api test"
    local note_id
    note_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.record.id' 2>/dev/null)
    api_request_v2 "GET" "${base}/records/${note_id}" "" 200 "Get the commented record"
    assert_json "GET returns the comment" "$LAST_RESPONSE_BODY" '.data.record.comment' "owned by the api test"
    api_request_v2 "GET" "${base}/records" "" 200 "List records with comments"
    assert_json "Listing returns the comment" "$LAST_RESPONSE_BODY" '[.data.records[] | select(.type == "TXT" and (.name | startswith("note."))) | .comment] | join(",")' "owned by the api test"
    assert_json "A record without a comment reports null" "$LAST_RESPONSE_BODY" '[.data.records[] | select(.type == "AAAA") | .comment | tostring] | join(",")' "null"
    api_request_v2 "GET" "${base}/records?comment=BY%20THE%20API" "" 200 "Filter records by comment"
    assert_json "Comment filter finds only the commented record" "$LAST_RESPONSE_BODY" '.data.records | map(.content) | join(",")' "hello"
    api_request_v2 "GET" "${base}/records?comment=no-such-comment" "" 200 "Filter records by a comment nobody has"
    assert_json "Unmatched comment filter is empty" "$LAST_RESPONSE_BODY" '.data.records | length' "0"
    api_request_v2 "GET" "${base}/records?q=api%20test" "" 200 "q does not search comments"
    assert_json "q ignores the comment" "$LAST_RESPONSE_BODY" '.data.records | length' "0"
    api_request_v2 "PUT" "${base}/records/${note_id}" '{"comment":"changed by the api test"}' 200 "Change the record comment"
    assert_json "PUT returns the new comment" "$LAST_RESPONSE_BODY" '.data.record.comment' "changed by the api test"

    api_request_v2 "DELETE" "/zones/${zone_id}" "" 204 "Delete listing test zone" || true
}

##############################################################################
# Test: Zone and User Listing (q filter, sort, paging)
##############################################################################

cleanup_existing_listing_test_data() {
    # The listing tests assert exact counts, so leftovers of an aborted run must go first
    local zones users id
    zones=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/zones" 2>/dev/null)
    for id in $(echo "$zones" | jq -r '.data.zones[]? | select(.name | IN("zlist-a.example.com", "zlist-b.example.com", "zlist-c.example.com")) | .id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
            "${API_BASE_URL}/api/v2/zones/${id}" >/dev/null 2>&1 || true
    done

    users=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null)
    for id in $(echo "$users" | jq -r '.data.users[]? | select(.username | IN("zlist_user_a", "zlist_user_b")) | .user_id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
            "${API_BASE_URL}/api/v2/users/${id}" >/dev/null 2>&1 || true
    done
}

test_zone_user_listing() {
    print_section "Zone and User Listing Tests (q filter, sort, paging)"

    cleanup_existing_listing_test_data

    local zone_ids=()
    local zone
    for zone in '{"name":"zlist-b.example.com","type":"MASTER"}' '{"name":"zlist-a.example.com","type":"NATIVE"}' '{"name":"zlist-c.example.com","type":"MASTER"}'; do
        if api_request_v2 "POST" "/zones" "$zone" 201 "Create zone for listing tests"; then
            zone_ids+=("$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")")
        fi
    done

    # Substring filter on the zone name, case-insensitive
    api_request_v2 "GET" "/zones?q=ZLIST-" "" 200 "Filter zones by name substring"
    assert_json "q finds the three listing zones" "$LAST_RESPONSE_BODY" '.data.zones | length' "3"
    assert_json "No pagination without per_page" "$LAST_RESPONSE_BODY" 'has("pagination")' "false"

    # Sorting
    api_request_v2 "GET" "/zones?q=zlist-&sort=type:desc,name" "" 200 "Sort zones by type desc, then name"
    assert_json "NATIVE before MASTER, then by name" "$LAST_RESPONSE_BODY" '.data.zones | map(.name) | join(",")' "zlist-a.example.com,zlist-b.example.com,zlist-c.example.com"
    api_request_v2 "GET" "/zones?sort=count_records" "" 400 "Reject unknown zone sort field"

    # Paging after filter and sort
    api_request_v2 "GET" "/zones?q=zlist-&sort=name:desc&per_page=2&page=2" "" 200 "Second page of filtered zones"
    assert_json "Second page holds the last zone" "$LAST_RESPONSE_BODY" '.data.zones | map(.name) | join(",")' "zlist-a.example.com"
    assert_json "Pagination total counts the filtered zones" "$LAST_RESPONSE_BODY" '.pagination.total' "3"
    assert_json "Pagination last_page" "$LAST_RESPONSE_BODY" '.pagination.last_page' "2"

    local user_ids=()
    local user
    for user in '{"username":"zlist_user_b","password":"SecureTestPass1234","fullname":"Listing Bravo","email":"zlist-b@example.com","description":"","perm_templ":1,"active":true}' \
                '{"username":"zlist_user_a","password":"SecureTestPass1234","fullname":"Listing Alpha","email":"zlist-a@example.com","description":"","perm_templ":1,"active":true}'; do
        if api_request_v2 "POST" "/users" "$user" 201 "Create user for listing tests"; then
            user_ids+=("$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')")
        fi
    done

    api_request_v2 "GET" "/users?q=ZLIST&sort=username:desc" "" 200 "Filter and sort users"
    assert_json "q finds both users, sorted by username descending" "$LAST_RESPONSE_BODY" '.data.users | map(.username) | join(",")' "zlist_user_b,zlist_user_a"
    api_request_v2 "GET" "/users?q=listing%20alpha" "" 200 "Filter users by full name"
    assert_json "Full name search finds one user" "$LAST_RESPONSE_BODY" '.data.users | map(.username) | join(",")' "zlist_user_a"
    api_request_v2 "GET" "/users?q=zlist&sort=email&per_page=1&page=2" "" 200 "Second page of filtered users"
    assert_json "Second page by email holds user b" "$LAST_RESPONSE_BODY" '.data.users | map(.username) | join(",")' "zlist_user_b"
    assert_json "User pagination total counts the filtered users" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    api_request_v2 "GET" "/users?sort=password" "" 400 "Reject unknown user sort field"

    local id
    for id in "${user_ids[@]}"; do
        api_request_v2 "DELETE" "/users/${id}" "" 200 "Delete listing test user" || true
    done
    for id in "${zone_ids[@]}"; do
        api_request_v2 "DELETE" "/zones/${id}" "" 204 "Delete listing test zone" || true
    done
}

##############################################################################
# Test: PTR Auto-Creation
##############################################################################

test_ptr_autocreation() {
    print_section "PTR Auto-Creation Tests"

    # Prerequisites: Create forward zone and reverse zone
    print_info "Creating forward zone..."
    local forward_zone='{"name":"ptr-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$forward_zone" 201 "Create forward zone"; then
        TEST_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created forward zone ID: $TEST_ZONE_ID"
    else
        print_fail "Failed to create forward zone - skipping PTR tests"
        return 1
    fi

    print_info "Setting up reverse zone (2.0.192.in-addr.arpa)..."
    local reverse_zone='{"name":"2.0.192.in-addr.arpa","type":"MASTER"}'

    # Try to create reverse zone, but it may already exist from test data
    local rev_response
    rev_response=$(curl -s -w "\n%{http_code}" \
        -H "X-API-Key: $API_KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
        -X POST -d "$reverse_zone" "${API_BASE_URL}/api/v2/zones" 2>/dev/null)
    local rev_code=$(echo "$rev_response" | tail -1)
    local rev_body=$(echo "$rev_response" | sed '$d')
    if [[ "$rev_code" == "201" ]]; then
        track_created_zone "2.0.192.in-addr.arpa" "$rev_body"
    fi

    if [[ "$rev_code" == "201" ]]; then
        TEST_REVERSE_ZONE_ID=$(echo "$rev_body" | grep -o '"zone_id":[^,}]*' | head -1 | sed 's/.*://; s/"//g; s/ //g')
        CREATED_REVERSE_ZONE=true
        print_info "Created reverse zone ID: $TEST_REVERSE_ZONE_ID"
    else
        # Reverse zone already exists from test data - look it up by name
        print_info "Reverse zone already exists, looking up ID..."
        local existing_zones
        existing_zones=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
            "${API_BASE_URL}/api/v2/zones?name=2.0.192.in-addr.arpa" 2>/dev/null | jq -r '[.data.zones[]? | select(.name=="2.0.192.in-addr.arpa") | .id][0] // empty')
        if [[ -n "$existing_zones" ]]; then
            TEST_REVERSE_ZONE_ID="$existing_zones"
            print_info "Found existing reverse zone ID: $TEST_REVERSE_ZONE_ID"
        fi
    fi

    # The reverse zone outlives a run, so a PTR left by the previous run would make creation report "already exists"
    if [[ -n "$TEST_REVERSE_ZONE_ID" ]]; then
        cleanup_stale_ptr_records "100.2.0.192.in-addr.arpa"
    fi

    # Test 1: Create A record WITH PTR auto-creation
    local record_with_ptr='{
        "name": "host1",
        "type": "A",
        "content": "192.0.2.100",
        "ttl": 3600,
        "create_ptr": true
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$record_with_ptr" 201 "Create A record with PTR auto-creation"

    # Check if PTR was created (response should mention it)
    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "\"ptr_created\":true" ]]; then
        print_pass "PTR record auto-creation succeeded"
    else
        print_fail "PTR record auto-creation did not report ptr_created:true"
        echo "Response: $LAST_RESPONSE_BODY"
    fi

    # Test 2: Create A record WITHOUT PTR auto-creation (default)
    local record_no_ptr='{
        "name": "host2",
        "type": "A",
        "content": "192.0.2.101",
        "ttl": 3600
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$record_no_ptr" 201 "Create A record without PTR (default)"

    # Test 3: Create AAAA record with PTR
    local aaaa_with_ptr='{
        "name": "host3",
        "type": "AAAA",
        "content": "2001:db8::100",
        "ttl": 3600,
        "create_ptr": true
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$aaaa_with_ptr" 201 "Create AAAA record with PTR"

    # Test 4: create_ptr on CNAME (should be ignored)
    local cname_with_ptr='{
        "name": "alias",
        "type": "CNAME",
        "content": "host1.ptr-test.example.com.",
        "ttl": 3600,
        "create_ptr": true
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$cname_with_ptr" 201 "PTR flag ignored on CNAME"

    # Test 5: Verify reverse zone has PTR records (if reverse zone exists)
    if [[ -n "$TEST_REVERSE_ZONE_ID" ]]; then
        api_request_v2 "GET" "/zones/$TEST_REVERSE_ZONE_ID/records" "" 200 "List records in reverse zone"

        increment_test
        if [[ "$LAST_RESPONSE_BODY" =~ "100.2.0.192.in-addr.arpa" ]]; then
            print_pass "PTR record found in reverse zone"
        else
            print_fail "PTR record 100.2.0.192.in-addr.arpa not found in the reverse zone"
        fi
    fi

    print_info "PTR auto-creation tests completed"
}

##############################################################################
# Test: PTR sync on record update (issue #1255)
##############################################################################

# Remove PTR records by name from the shared reverse zone. The reverse zone
# survives between runs when it wasn't created by this suite, so leftover PTRs
# from a previous run would make PTR creation fail with "already exists".
cleanup_stale_ptr_records() {
    local records
    records=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/zones/${TEST_REVERSE_ZONE_ID}/records" 2>/dev/null)

    local name id
    for name in "$@"; do
        for id in $(echo "$records" | jq -r ".data.records[]? | select(.type == \"PTR\" and .name == \"$name\") | .id" 2>/dev/null); do
            curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
                "${API_BASE_URL}/api/v2/zones/${TEST_REVERSE_ZONE_ID}/records/${id}" >/dev/null 2>&1 || true
        done
    done
}

test_ptr_update() {
    print_section "PTR Update Tests"

    if [[ -z "$TEST_ZONE_ID" || -z "$TEST_REVERSE_ZONE_ID" ]]; then
        print_fail "PTR update tests need the forward and reverse test zones, which were not set up"
        return 1
    fi

    cleanup_stale_ptr_records "200.2.0.192.in-addr.arpa" "201.2.0.192.in-addr.arpa" "202.2.0.192.in-addr.arpa"

    # Seed an A record with PTR so we have something to update.
    local seed='{
        "name": "ptr-upd",
        "type": "A",
        "content": "192.0.2.200",
        "ttl": 3600,
        "create_ptr": true
    }'
    if ! api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$seed" 201 "Seed A record (192.0.2.200) with PTR"; then
        print_fail "Failed to seed record - skipping PTR update tests"
        return 1
    fi
    local PTR_UPD_RECORD_ID
    PTR_UPD_RECORD_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "id")

    # Test 1: change IP with update_ptr=true - old PTR should go, new PTR should appear.
    local update_change_ip='{
        "name": "ptr-upd",
        "type": "A",
        "content": "192.0.2.201",
        "ttl": 3600,
        "update_ptr": true
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/records/$PTR_UPD_RECORD_ID" "$update_change_ip" 200 "Update A record IP with update_ptr=true"

    # On the API backend a record id encodes its content, so changing the IP
    # retires the old id. Take the one the update reports back.
    PTR_UPD_RECORD_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "id")

    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "\"ptr_updated\":true" ]]; then
        print_pass "ptr_updated flag is true in response"
    else
        print_fail "ptr_updated flag missing or false in response"
    fi

    # Verify new PTR exists and old PTR is gone.
    api_request_v2 "GET" "/zones/$TEST_REVERSE_ZONE_ID/records" "" 200 "List reverse zone after PTR update"

    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "201.2.0.192.in-addr.arpa" ]]; then
        print_pass "New PTR (201.2.0.192.in-addr.arpa) found in reverse zone"
    else
        print_fail "New PTR not found in reverse zone"
    fi

    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "200.2.0.192.in-addr.arpa" ]]; then
        print_fail "Old PTR (200.2.0.192.in-addr.arpa) still present in reverse zone"
    else
        print_pass "Old PTR removed from reverse zone"
    fi

    # Test 2: update without update_ptr should not touch PTRs.
    local update_no_ptr='{
        "name": "ptr-upd",
        "type": "A",
        "content": "192.0.2.202",
        "ttl": 3600
    }'
    api_request_v2 "PUT" "/zones/$TEST_ZONE_ID/records/$PTR_UPD_RECORD_ID" "$update_no_ptr" 200 "Update A record IP without update_ptr"

    api_request_v2 "GET" "/zones/$TEST_REVERSE_ZONE_ID/records" "" 200 "List reverse zone after silent update"

    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "201.2.0.192.in-addr.arpa" ]]; then
        print_pass "PTR for previous IP (201) still present (update_ptr default off)"
    else
        print_fail "PTR for previous IP unexpectedly removed"
    fi

    print_info "PTR update tests completed"
}

##############################################################################
# Test: Server-side TTL defaults (issue #1032, 4.5.0)
##############################################################################

test_ttl_defaults() {
    print_section "TTL Default Resolution Tests"

    if [[ -z "$TEST_ZONE_ID" || -z "$TEST_REVERSE_ZONE_ID" ]]; then
        print_fail "TTL default tests need the forward and reverse test zones, which were not set up"
        return 1
    fi

    # Create an A record on the forward zone without a ttl field.
    # Without dns.ttl_reverse configured the server should fall back to dns.ttl.
    local record_no_ttl='{
        "name": "ttl-default-a",
        "type": "A",
        "content": "192.0.2.50"
    }'

    if api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records" "$record_no_ttl" 201 "Create A record without ttl (forward zone)"; then
        local returned_ttl
        returned_ttl=$(extract_json_field "$LAST_RESPONSE_BODY" "ttl")
        increment_test
        if [[ "$returned_ttl" =~ ^[0-9]+$ && "$returned_ttl" -gt 0 ]]; then
            print_pass "Forward A record default ttl is numeric: $returned_ttl"
        else
            print_fail "Forward A record default ttl unexpected: $returned_ttl"
        fi
    fi

    # Create a PTR record on the reverse zone without a ttl field.
    # The server resolves dns.ttl_reverse (when set) or dns.ttl otherwise.
    cleanup_stale_ptr_records "51.2.0.192.in-addr.arpa"
    local ptr_no_ttl='{
        "name": "51.2.0.192.in-addr.arpa",
        "type": "PTR",
        "content": "ttl-default.example.com"
    }'

    if api_request_v2 "POST" "/zones/$TEST_REVERSE_ZONE_ID/records" "$ptr_no_ttl" 201 "Create PTR record without ttl (reverse zone)"; then
        local returned_ttl
        returned_ttl=$(extract_json_field "$LAST_RESPONSE_BODY" "ttl")
        increment_test
        if [[ "$returned_ttl" =~ ^[0-9]+$ && "$returned_ttl" -gt 0 ]]; then
            print_pass "Reverse PTR record default ttl is numeric: $returned_ttl"
        else
            print_fail "Reverse PTR record default ttl unexpected: $returned_ttl"
        fi
    fi

    print_info "TTL default tests completed"
}

##############################################################################
# Test: Bulk Operations
##############################################################################

test_bulk_operations() {
    print_section "Bulk Operations Tests"

    # Prerequisites: Create test zone
    print_info "Creating test zone for bulk operations..."
    local zone_data='{"name":"bulk-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create test zone"; then
        TEST_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $TEST_ZONE_ID"
    else
        print_fail "Failed to create test zone - skipping bulk tests"
        return 1
    fi

    # Test 1: Bulk create 10 records
    local bulk_create='{
        "operations": [
            {"action":"create","name":"bulk1","type":"A","content":"192.0.2.1","ttl":3600},
            {"action":"create","name":"bulk2","type":"A","content":"192.0.2.2","ttl":3600},
            {"action":"create","name":"bulk3","type":"A","content":"192.0.2.3","ttl":3600},
            {"action":"create","name":"bulk4","type":"A","content":"192.0.2.4","ttl":3600},
            {"action":"create","name":"bulk5","type":"A","content":"192.0.2.5","ttl":3600},
            {"action":"create","name":"bulk6","type":"A","content":"192.0.2.6","ttl":3600},
            {"action":"create","name":"bulk7","type":"A","content":"192.0.2.7","ttl":3600},
            {"action":"create","name":"bulk8","type":"A","content":"192.0.2.8","ttl":3600},
            {"action":"create","name":"bulk9","type":"A","content":"192.0.2.9","ttl":3600},
            {"action":"create","name":"bulk10","type":"A","content":"192.0.2.10","ttl":3600}
        ]
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_create" 200 "Bulk create 10 records"

    # Verify response
    increment_test
    if [[ "$LAST_RESPONSE_BODY" =~ "\"created\":10" ]]; then
        print_pass "Bulk operation created exactly 10 records"
    else
        print_fail "Bulk operation should have created 10 records"
    fi

    # Test 2: Get records and extract IDs for update/delete
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records" "" 200 "Get all records"

    # Extract first record ID for testing
    local first_record_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")

    # Test 3: Bulk mixed operations (create + update + delete)
    if [[ -n "$first_record_id" ]]; then
        local bulk_mixed="{
            \"operations\": [
                {\"action\":\"create\",\"name\":\"new1\",\"type\":\"A\",\"content\":\"192.0.2.50\",\"ttl\":3600},
                {\"action\":\"update\",\"id\":$first_record_id,\"content\":\"192.0.2.99\"},
                {\"action\":\"delete\",\"id\":$first_record_id}
            ]
        }"
        # Note: This will fail because we can't update and delete same record
        # Let's do a valid mixed operation instead

        local bulk_valid="{
            \"operations\": [
                {\"action\":\"create\",\"name\":\"new1\",\"type\":\"A\",\"content\":\"192.0.2.50\",\"ttl\":3600},
                {\"action\":\"create\",\"name\":\"new2\",\"type\":\"A\",\"content\":\"192.0.2.51\",\"ttl\":3600}
            ]
        }"
        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_valid" 200 "Bulk mixed operations"
    fi

    # Test 4: Bulk operation with validation error (should rollback)
    local bulk_invalid='{
        "operations": [
            {"action":"create","name":"valid","type":"A","content":"192.0.2.20","ttl":3600},
            {"action":"create","name":"invalid","type":"A","content":"999.999.999.999","ttl":3600}
        ]
    }'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_invalid" 400 "Bulk with invalid record (atomic rollback)"

    # Test 5: Verify rollback (valid record should not exist)
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records" "" 200 "Verify rollback"

    if [[ "${DNS_BACKEND:-sql}" == "api" ]]; then
        # Writes go straight to PowerDNS over REST, which no PDO transaction can
        # undo, so the controller deliberately skips one (ZonesRecordsBulkController
        # sets $useTransaction = !isApiBackend()). A partial batch is expected here.
        skip "Atomic rollback is not available on the API backend"
    # Match the full field: a bare 192.0.2.20 is also a prefix of the
    # 192.0.2.20x addresses the PTR tests leave in this same zone
    elif [[ ! "$LAST_RESPONSE_BODY" =~ \"content\":\"192\.0\.2\.20\" ]]; then
        increment_test
        print_pass "Transaction rolled back correctly (no partial records)"
    else
        increment_test
        print_fail "Rollback failed - found record that should have been rolled back"
    fi

    # Test 6: Empty operations array
    local bulk_empty='{"operations":[]}'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_empty" 400 "Reject empty operations array"

    # Test 7: Invalid action type
    local bulk_bad_action='{"operations":[{"action":"invalid","name":"test","type":"A","content":"192.0.2.1"}]}'
    api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_bad_action" 400 "Reject invalid action type"

    # Test 7b: per-operation comment and create_ptr (the PTR lands in the reverse zone of the PTR tests)
    if [[ -n "$TEST_REVERSE_ZONE_ID" ]]; then
        cleanup_stale_ptr_records "150.2.0.192.in-addr.arpa"
        local bulk_ptr='{
            "comment": "ticket-1675",
            "operations": [
                {"action":"create","name":"bulkptr","type":"A","content":"192.0.2.150","ttl":3600,"comment":"bulk web","create_ptr":true},
                {"action":"create","name":"bulknoptr","type":"A","content":"10.250.250.250","ttl":3600,"create_ptr":true}
            ]
        }'
        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_ptr" 200 "Bulk create with comment and create_ptr"
        assert_json "Bulk created both records" "$LAST_RESPONSE_BODY" '.data.created' "2"
        assert_json "Missing reverse zone is one warning" "$LAST_RESPONSE_BODY" '.data.warnings | length' "1"
        assert_json "Warning names the operation" "$LAST_RESPONSE_BODY" '.data.warnings[0] | startswith("Operation 1 (create): PTR record creation failed")' "true"
        assert_json "Errors stay empty" "$LAST_RESPONSE_BODY" '.data.errors | length' "0"

        api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records?name=bulkptr" "" 200 "Get the bulk record with a comment"
        assert_json "Per-operation comment is stored" "$LAST_RESPONSE_BODY" '[.data.records[] | select(.type == "A") | .comment] | join(",")' "bulk web"
        local bulk_ptr_id
        bulk_ptr_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '[.data.records[] | select(.type == "A")][0].id' 2>/dev/null)
        # API backend ids are base64url strings, so the JSON body needs the id quoted as jq prints it
        local bulk_ptr_json
        bulk_ptr_json=$(echo "$LAST_RESPONSE_BODY" | jq -c '[.data.records[] | select(.type == "A")][0].id' 2>/dev/null)

        api_request_v2 "GET" "/zones/$TEST_REVERSE_ZONE_ID/records" "" 200 "List the reverse zone after bulk create_ptr"
        assert_json "Bulk create_ptr wrote one PTR" "$LAST_RESPONSE_BODY" '[.data.records[] | select(.type == "PTR" and (.name | startswith("150.2.0.192")) and (.content | startswith("bulkptr.bulk-test.example.com")))] | length' "1"

        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "{\"operations\":[{\"action\":\"update\",\"id\":$bulk_ptr_json,\"comment\":\"bulk web 2\"}]}" 200 "Bulk update replaces the comment"
        assert_json "Update reports no warnings" "$LAST_RESPONSE_BODY" '.data.warnings | length' "0"
        api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records/$bulk_ptr_id" "" 200 "Get the record after the bulk comment update"
        assert_json "Bulk update stored the new comment" "$LAST_RESPONSE_BODY" '.data.record.comment' "bulk web 2"

        # Test 7c: dry_run validates and reports, and writes nothing
        cleanup_stale_ptr_records "151.2.0.192.in-addr.arpa"
        local bulk_dry="{\"dry_run\":true,\"operations\":[{\"action\":\"create\",\"name\":\"bulkdry\",\"type\":\"A\",\"content\":\"192.0.2.151\",\"ttl\":3600,\"comment\":\"dry\",\"create_ptr\":true},{\"action\":\"update\",\"id\":$bulk_ptr_json,\"content\":\"192.0.2.152\",\"comment\":\"dry update\"}]}"
        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_dry" 200 "Bulk dry run"
        assert_json "Dry run is flagged" "$LAST_RESPONSE_BODY" '.data.dry_run' "true"
        assert_json "Dry run reports the create" "$LAST_RESPONSE_BODY" '.data.created' "1"
        assert_json "Dry run reports the update" "$LAST_RESPONSE_BODY" '.data.updated' "1"
        assert_json "Dry run reports no failures" "$LAST_RESPONSE_BODY" '.data.failed' "0"
        assert_json "Dry run has no warnings" "$LAST_RESPONSE_BODY" '.data.warnings | length' "0"

        api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records?name=bulkdry" "" 200 "Get the dry-run record"
        assert_json "Dry run created no record" "$LAST_RESPONSE_BODY" '.data.records | length' "0"
        api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records/$bulk_ptr_id" "" 200 "Get the record after the dry-run update"
        assert_json "Dry run left the content alone" "$LAST_RESPONSE_BODY" '.data.record.content' "192.0.2.150"
        assert_json "Dry run left the comment alone" "$LAST_RESPONSE_BODY" '.data.record.comment' "bulk web 2"
        api_request_v2 "GET" "/zones/$TEST_REVERSE_ZONE_ID/records" "" 200 "List the reverse zone after the dry run"
        assert_json "Dry run wrote no PTR" "$LAST_RESPONSE_BODY" '[.data.records[] | select(.type == "PTR" and (.name | startswith("151.2.0.192")))] | length' "0"

        local bulk_dry_bad='{"dry_run":true,"operations":[{"action":"create","name":"bulkdrybad","type":"A","content":"not-an-address","ttl":3600}]}'
        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" "$bulk_dry_bad" 400 "Bulk dry run reports an invalid operation"
        assert_json "Dry run failure is flagged" "$LAST_RESPONSE_BODY" '.data.dry_run' "true"
        assert_json "Dry run failure counts the operation" "$LAST_RESPONSE_BODY" '.data.failed' "1"

        api_request_v2 "POST" "/zones/$TEST_ZONE_ID/records/bulk" '{"dry_run":"maybe","operations":[{"action":"create","name":"x","type":"A","content":"192.0.2.9"}]}' 400 "Reject a non-boolean dry_run"
    else
        skip "Bulk create_ptr needs the reverse zone from the PTR tests"
    fi

    # Test 8: Bulk delete all test records
    api_request_v2 "GET" "/zones/$TEST_ZONE_ID/records?type=A" "" 200 "Get all A records"

    # Count records (for info)
    local record_count=$(echo "$LAST_RESPONSE_BODY" | grep -o "\"id\"" | wc -l | tr -d ' ')
    print_info "Found $record_count A records before bulk delete"

    print_info "Bulk operations tests completed"
}

##############################################################################
# Test: Disabled Record Creation
##############################################################################

test_disabled_records() {
    print_section "Disabled Record Tests"

    # Prerequisites: Create test zone
    print_info "Creating test zone for disabled record tests..."
    local zone_data='{"name":"disabled-test.example.com","type":"MASTER"}'
    local disabled_zone_id=""

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create zone for disabled record tests"; then
        disabled_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $disabled_zone_id"
    else
        print_fail "Failed to create test zone - skipping disabled record tests"
        return 1
    fi

    # Test 1: Create record with disabled=true
    local disabled_record='{
        "name": "disabled-host",
        "type": "A",
        "content": "192.0.2.50",
        "ttl": 3600,
        "disabled": true
    }'
    if api_request_v2 "POST" "/zones/$disabled_zone_id/records" "$disabled_record" 201 "Create record with disabled=true"; then
        local disabled_record_id
        disabled_record_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
        print_info "Created disabled record ID: $disabled_record_id"

        # Test 2: Verify record is disabled when retrieved
        if [[ -n "$disabled_record_id" ]]; then
            api_request_v2 "GET" "/zones/$disabled_zone_id/records/$disabled_record_id" "" 200 "Get disabled record"

            increment_test
            if echo "$LAST_RESPONSE_BODY" | grep -q '"disabled":true'; then
                print_pass "Record is correctly marked as disabled"
            else
                print_fail "Record should be disabled but is not"
                echo "Response: $LAST_RESPONSE_BODY"
            fi

            # Cleanup the record
            api_request_v2 "DELETE" "/zones/$disabled_zone_id/records/$disabled_record_id" "" 204 "Delete disabled record" || true
        fi
    fi

    # Test 3: Create record with disabled=false (default behavior)
    local enabled_record='{
        "name": "enabled-host",
        "type": "A",
        "content": "192.0.2.51",
        "ttl": 3600,
        "disabled": false
    }'
    if api_request_v2 "POST" "/zones/$disabled_zone_id/records" "$enabled_record" 201 "Create record with disabled=false"; then
        local enabled_record_id
        enabled_record_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
        print_info "Created enabled record ID: $enabled_record_id"

        # Test 4: Verify record is enabled when retrieved
        if [[ -n "$enabled_record_id" ]]; then
            api_request_v2 "GET" "/zones/$disabled_zone_id/records/$enabled_record_id" "" 200 "Get enabled record"

            increment_test
            if echo "$LAST_RESPONSE_BODY" | grep -q '"disabled":false'; then
                print_pass "Record is correctly marked as enabled"
            else
                print_fail "Record should be enabled but is not"
                echo "Response: $LAST_RESPONSE_BODY"
            fi

            # Cleanup the record
            api_request_v2 "DELETE" "/zones/$disabled_zone_id/records/$enabled_record_id" "" 204 "Delete enabled record" || true
        fi
    fi

    # Test 5: Create record without disabled field (should default to enabled)
    local default_record='{
        "name": "default-host",
        "type": "A",
        "content": "192.0.2.52",
        "ttl": 3600
    }'
    if api_request_v2 "POST" "/zones/$disabled_zone_id/records" "$default_record" 201 "Create record without disabled field (default)"; then
        local default_record_id
        default_record_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")

        if [[ -n "$default_record_id" ]]; then
            api_request_v2 "GET" "/zones/$disabled_zone_id/records/$default_record_id" "" 200 "Get default record"

            increment_test
            if echo "$LAST_RESPONSE_BODY" | grep -q '"disabled":false'; then
                print_pass "Record defaults to enabled when disabled field omitted"
            else
                print_fail "Record should default to enabled"
                echo "Response: $LAST_RESPONSE_BODY"
            fi

            api_request_v2 "DELETE" "/zones/$disabled_zone_id/records/$default_record_id" "" 204 "Delete default record" || true
        fi
    fi

    # Test 6: Create disabled record via RRSet
    local disabled_rrset='{
        "name": "disabled-rrset",
        "type": "A",
        "ttl": 3600,
        "records": [
            {"content": "192.0.2.60", "disabled": true}
        ]
    }'
    api_request_v2 "PUT" "/zones/$disabled_zone_id/rrsets" "$disabled_rrset" 200 "Create RRSet with disabled record"

    api_request_v2 "GET" "/zones/$disabled_zone_id/rrsets/disabled-rrset/A" "" 200 "Get disabled RRSet"
    increment_test
    if echo "$LAST_RESPONSE_BODY" | grep -q '"disabled":true'; then
        print_pass "RRSet record is correctly marked as disabled"
    else
        print_fail "RRSet record should be disabled"
        echo "Response: $LAST_RESPONSE_BODY"
    fi

    # Cleanup: delete the test zone
    if [[ -n "$disabled_zone_id" ]]; then
        api_request_v2 "DELETE" "/zones/$disabled_zone_id" "" 204 "Delete disabled test zone" || true
    fi

    print_info "Disabled record tests completed"
}

##############################################################################
# Test: Master Port Syntax
##############################################################################

test_master_port_syntax() {
    print_section "Master Port Syntax Tests"

    # Test 1: Create SLAVE zone with simple IP
    local slave_simple='{"name":"slave-simple.example.com","type":"SLAVE","masters":"192.0.2.1"}'
    api_request_v2 "POST" "/zones" "$slave_simple" 201 "Create SLAVE zone with simple IP"

    if [[ "$LAST_RESPONSE_CODE" -eq 201 ]]; then
        TEST_SLAVE_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created SLAVE zone ID: $TEST_SLAVE_ZONE_ID"
    fi

    # Test 2: Create SLAVE zone with IP:port
    local slave_port='{"name":"slave-port.example.com","type":"SLAVE","masters":"192.0.2.1:5300"}'
    api_request_v2 "POST" "/zones" "$slave_port" 201 "Create SLAVE zone with IP:port"

    # Test 3: Create SLAVE zone with multiple IPs and ports
    local slave_multi='{"name":"slave-multi.example.com","type":"SLAVE","masters":"192.0.2.1:5300,192.0.2.2:5300"}'
    api_request_v2 "POST" "/zones" "$slave_multi" 201 "Create SLAVE zone with multiple IP:port"

    # Test 4: Create SLAVE zone with IPv6 and port
    local slave_ipv6='{"name":"slave-ipv6.example.com","type":"SLAVE","masters":"[2001:db8::1]:5300"}'
    api_request_v2 "POST" "/zones" "$slave_ipv6" 201 "Create SLAVE zone with IPv6:port"

    # Test 5: Mixed IPv4 and IPv6
    local slave_mixed='{"name":"slave-mixed.example.com","type":"SLAVE","masters":"192.0.2.1:5300,[2001:db8::1]:5300"}'
    api_request_v2 "POST" "/zones" "$slave_mixed" 201 "Create SLAVE zone with mixed IPv4/IPv6"

    # Test 6: Invalid port number (too high)
    local slave_bad_port='{"name":"slave-bad-port.example.com","type":"SLAVE","masters":"192.0.2.1:99999"}'
    api_request_v2 "POST" "/zones" "$slave_bad_port" 400 "Reject invalid port number"

    # Test 7: Invalid port number (zero)
    local slave_zero_port='{"name":"slave-zero.example.com","type":"SLAVE","masters":"192.0.2.1:0"}'
    api_request_v2 "POST" "/zones" "$slave_zero_port" 400 "Reject zero port number"

    # Test 8: Invalid IPv4 address
    local slave_bad_ip='{"name":"slave-bad-ip.example.com","type":"SLAVE","masters":"999.999.999.999:5300"}'
    api_request_v2 "POST" "/zones" "$slave_bad_ip" 400 "Reject invalid IPv4 address"

    # Test 9: Invalid IPv6 address
    local slave_bad_ipv6='{"name":"slave-bad-ipv6.example.com","type":"SLAVE","masters":"[gggg:hhhh::1]:5300"}'
    api_request_v2 "POST" "/zones" "$slave_bad_ipv6" 400 "Reject invalid IPv6 address"

    # Test 10: IPv6 ambiguous format (treated as plain IPv6, not IPv6:port)
    # Note: "2001:db8::1:5300" is a valid IPv6 address, not IPv6 with port
    # To specify port with IPv6, brackets are required: "[2001:db8::1]:5300"
    local slave_no_brackets='{"name":"slave-no-brackets.example.com","type":"SLAVE","masters":"2001:db8::1:5300"}'
    api_request_v2 "POST" "/zones" "$slave_no_brackets" 201 "Accept ambiguous IPv6 format (no brackets = plain IPv6)"

    # Test 11: Update zone master servers
    if [[ -n "$TEST_SLAVE_ZONE_ID" ]]; then
        local update_master='{"master":"192.0.2.10:5300,192.0.2.11:5300"}'
        api_request_v2 "PUT" "/zones/$TEST_SLAVE_ZONE_ID" "$update_master" 200 "Update zone master servers"

        # Verify PUT returns zone object
        assert_json_exists "Zone PUT returns zone name" "$LAST_RESPONSE_BODY" '.data.zone.name'
        assert_json_exists "Zone PUT returns zone type" "$LAST_RESPONSE_BODY" '.data.zone.type'
    fi

    # Test: Update zone description
    if [[ -n "$TEST_SLAVE_ZONE_ID" ]]; then
        local update_desc='{"description":"Updated description via API"}'
        api_request_v2 "PUT" "/zones/$TEST_SLAVE_ZONE_ID" "$update_desc" 200 "Update zone description"
        assert_json "Zone description updated" "$LAST_RESPONSE_BODY" '.data.zone.description' "Updated description via API"
    fi

    # Test 12: Verify master servers format in GET response
    if [[ -n "$TEST_SLAVE_ZONE_ID" ]]; then
        api_request_v2 "GET" "/zones/$TEST_SLAVE_ZONE_ID" "" 200 "Get SLAVE zone details"

        # Verify zone GET returns all fields
        assert_json_exists "Zone GET returns masters field" "$LAST_RESPONSE_BODY" '.data.zone.masters'
        assert_json_exists "Zone GET returns zone name" "$LAST_RESPONSE_BODY" '.data.zone.name'
        assert_json_exists "Zone GET returns zone type" "$LAST_RESPONSE_BODY" '.data.zone.type'
        # Verify account and description are present (even if null)
        increment_test
        local has_account=$(echo "$LAST_RESPONSE_BODY" | jq 'has("data") and (.data.zone | has("account"))' 2>/dev/null)
        local has_description=$(echo "$LAST_RESPONSE_BODY" | jq 'has("data") and (.data.zone | has("description"))' 2>/dev/null)
        if [[ "$has_account" == "true" ]] && [[ "$has_description" == "true" ]]; then
            print_pass "Zone GET includes account and description fields"
        else
            print_fail "Zone GET missing account or description field"
        fi
    fi

    # Test 13: MASTER zone should not require masters
    local master_no_masters='{"name":"master-nomasters.example.com","type":"MASTER"}'
    api_request_v2 "POST" "/zones" "$master_no_masters" 201 "MASTER zone without masters field"

    # Test 14: SLAVE zone without masters (should fail)
    local slave_no_masters='{"name":"slave-nomasters.example.com","type":"SLAVE"}'
    api_request_v2 "POST" "/zones" "$slave_no_masters" 400 "Reject SLAVE zone without masters"

    print_info "Master port syntax tests completed"
}

##############################################################################
# Test: Zone operation HTTP status codes (issue #1309)
##############################################################################

test_zone_status_codes() {
    print_section "Zone Status Code Tests"

    # Duplicate zone name returns 409
    local dup_zone='{"name":"dup-status-test.example.com","type":"MASTER"}'
    api_request_v2 "POST" "/zones" "$dup_zone" 201 "Create zone for duplicate test"
    local dup_zone_id=""
    if [[ "$LAST_RESPONSE_CODE" -eq 201 ]]; then
        dup_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    api_request_v2 "POST" "/zones" "$dup_zone" 409 "Reject duplicate zone name (already exists)"

    # One zone id (#1559): every listed id is the canonical id and opens that same zone
    api_request_v2 "GET" "/zones?per_page=1000" "" 200 "List zones for the id check"
    assert_json "Every listed id equals canonical_id" "$LAST_RESPONSE_BODY" '[.data.zones[] | select(.id != .canonical_id)] | length' "0"
    if [[ -n "$dup_zone_id" ]]; then
        assert_json "The created zone is listed under the id the create returned" "$LAST_RESPONSE_BODY" "[.data.zones[] | select(.id == ${dup_zone_id}) | .name] | join(\",\")" "dup-status-test.example.com"
        api_request_v2 "GET" "/zones/${dup_zone_id}" "" 200 "Open the created zone by its listed id"
        assert_json "The listed id opens that zone" "$LAST_RESPONSE_BODY" '.data.zone.name' "dup-status-test.example.com"
    fi

    # Operations on a non-existent zone return 404 (existence checked before permission)
    api_request_v2 "PUT" "/zones/999999" '{"type":"NATIVE"}' 404 "Update non-existent zone returns 404"
    assert_json "Update 404 uses v2 wrapper" "$LAST_RESPONSE_BODY" '.success' 'false'
    api_request_v2 "DELETE" "/zones/999999" "" 404 "Delete non-existent zone returns 404"
    assert_json "Delete 404 uses v2 wrapper" "$LAST_RESPONSE_BODY" '.success' 'false'

    # HEAD is scoped like GET and must reach the read handler, not fall through to 405
    if [[ -n "$dup_zone_id" ]]; then
        api_request_v2 "HEAD" "/zones/$dup_zone_id" "" 200 "HEAD on existing zone returns 200 (not 405)"
    fi

    # Unknown v2 endpoints return 404 in the v2 {success:false} wrapper
    api_request_v2 "GET" "/this-endpoint-does-not-exist" "" 404 "Unknown v2 endpoint returns 404"
    assert_json "Unknown-endpoint 404 uses v2 wrapper" "$LAST_RESPONSE_BODY" '.success' 'false'

    # Clean up the zone created for the duplicate test
    if [[ -n "$dup_zone_id" ]]; then
        api_request_v2 "DELETE" "/zones/$dup_zone_id" "" 204 "Delete duplicate-test zone"
    fi

    print_info "Zone status code tests completed"
}

##############################################################################
# Test: Groups API
##############################################################################

# Helper function for group API requests that don't use the standard pattern
api_request_groups() {
    local method=$1
    local endpoint=$2
    local data=${3:-}

    local url="${API_BASE_URL}/api/v2${endpoint}"
    local args=(-s -w "\n%{http_code}" -X "$method")

    args+=(-H "X-API-Key: ${API_KEY}")
    args+=(-H "Content-Type: application/json")
    args+=(-H "Accept: application/json")

    if [[ -n "$data" ]]; then
        args+=(-d "$data")
    fi

    curl "${args[@]}" "$url"
}

cleanup_existing_test_groups() {
    # Remove any test groups from previous runs
    local test_names=("Test Admins" "Updated Test Admins" "Debug Test" "Test Update Group" "Updated Name")

    for name in "${test_names[@]}"; do
        local group_id=$(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/groups" | jq -r ".data.groups[]? | select(.name == \"$name\") | .id" 2>/dev/null)
        if [[ -n "$group_id" ]]; then
            curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/groups/${group_id}" >/dev/null 2>&1 || true
        fi
    done
}

test_groups() {
    print_section "Groups API Tests"

    cleanup_existing_test_groups

    # Test 1: Create group
    increment_test
    print_test "Create new group"
    local response=$(api_request_groups POST "/groups" '{"name": "Test Admins", "description": "Test group for administrators", "perm_templ_id": 6}')
    local http_code=$(echo "$response" | tail -n1)
    local body=$(echo "$response" | sed '$d')

    if [[ "$http_code" == "201" ]]; then
        local success=$(echo "$body" | jq -r '.success')
        if [[ "$success" == "true" ]]; then
            TEST_GROUP_ID=$(echo "$body" | jq -r '.data.group.id')
            print_pass "Group created successfully (ID: $TEST_GROUP_ID)"
        else
            print_fail "Failed to create group"
        fi
    else
        print_fail "Failed to create group (HTTP $http_code)"
    fi

    # Test 2: List groups
    api_request_v2 "GET" "/groups" "" 200 "List all groups" || true

    # Test 3: Get group details
    if [[ -n "$TEST_GROUP_ID" ]]; then
        increment_test
        print_test "Get group details"
        response=$(api_request_groups GET "/groups/${TEST_GROUP_ID}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "200" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            local name=$(echo "$body" | jq -r '.data.group.name')
            if [[ "$success" == "true" ]] && [[ "$name" == "Test Admins" ]]; then
                print_pass "Retrieved group details"
            else
                print_fail "Failed to get group details"
            fi
        else
            print_fail "Failed to get group (HTTP $http_code)"
        fi
    fi

    # Test 4: Update group
    if [[ -n "$TEST_GROUP_ID" ]]; then
        increment_test
        print_test "Update group"
        response=$(api_request_groups PUT "/groups/${TEST_GROUP_ID}" '{"name": "Updated Test Admins", "description": "Updated description"}')
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "200" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            if [[ "$success" == "true" ]]; then
                print_pass "Group updated successfully"
                # Verify PUT returns group object
                local updated_name=$(echo "$body" | jq -r '.data.group.name')
                if [[ "$updated_name" == "Updated Test Admins" ]]; then
                    increment_test
                    print_pass "Group PUT returns updated group data"
                fi
            else
                print_fail "Failed to update group"
            fi
        else
            print_fail "Failed to update group (HTTP $http_code)"
        fi
    fi

    # Test 5: List group members
    if [[ -n "$TEST_GROUP_ID" ]]; then
        api_request_v2 "GET" "/groups/${TEST_GROUP_ID}/members" "" 200 "List group members" || true
    fi

    # Test 6: Add member to group
    if [[ -n "$TEST_GROUP_ID" ]] && [[ -z "$ADMIN_USER_ID" ]]; then
        increment_test
        print_fail "Add member to group skipped: admin user ID not resolved"
    elif [[ -n "$TEST_GROUP_ID" ]]; then
        TEST_USER_ID="$ADMIN_USER_ID"
        increment_test
        print_test "Add member to group"
        response=$(api_request_groups POST "/groups/${TEST_GROUP_ID}/members" "{\"user_id\": ${TEST_USER_ID}}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "201" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            if [[ "$success" == "true" ]]; then
                print_pass "Member added successfully"
            else
                print_fail "Failed to add member"
            fi
        else
            print_fail "Failed to add member (HTTP $http_code)"
        fi
    fi

    # Test 7: List group members again
    if [[ -n "$TEST_GROUP_ID" ]]; then
        api_request_v2 "GET" "/groups/${TEST_GROUP_ID}/members" "" 200 "List group members after addition" || true
    fi

    # Test 8: Remove member from group
    if [[ -n "$TEST_GROUP_ID" ]] && [[ -n "$TEST_USER_ID" ]]; then
        increment_test
        print_test "Remove member from group"
        response=$(api_request_groups DELETE "/groups/${TEST_GROUP_ID}/members/${TEST_USER_ID}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "200" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            if [[ "$success" == "true" ]]; then
                print_pass "Member removed successfully"
            else
                print_fail "Failed to remove member"
            fi
        else
            print_fail "Failed to remove member (HTTP $http_code)"
        fi
    fi

    # Test 9: List group zones
    if [[ -n "$TEST_GROUP_ID" ]]; then
        api_request_v2 "GET" "/groups/${TEST_GROUP_ID}/zones" "" 200 "List group zones" || true
    fi

    # Test 10: Assign zone to group
    if [[ -n "$TEST_GROUP_ID" ]]; then
        # Create a test zone for assignment
        local zone_assign_response
        zone_assign_response=$(curl -s -w "\n%{http_code}" -H "X-API-Key: $API_KEY" \
            -H "Content-Type: application/json" -H "Accept: application/json" \
            -X POST "${API_BASE_URL}/api/v2/zones" \
            -d '{"name":"group-assign-test.example.com","type":"MASTER"}' --max-time 30)
        local TEST_ZONE_ASSIGN_ID
        TEST_ZONE_ASSIGN_ID=$(echo "$zone_assign_response" | sed '$d' | jq -r '.data.zone_id // empty')
        track_created_zone "group-assign-test.example.com" "$(echo "$zone_assign_response" | sed '$d')"
        if [[ -z "$TEST_ZONE_ASSIGN_ID" ]]; then
            # Zone may already exist, look it up
            TEST_ZONE_ASSIGN_ID=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
                "${API_BASE_URL}/api/v2/zones?name=group-assign-test.example.com" --max-time 30 \
                | jq -r '.data.zones[0].id // empty')
        fi
        increment_test
        print_test "Assign zone to group"
        response=$(api_request_groups POST "/groups/${TEST_GROUP_ID}/zones" "{\"zone_id\": ${TEST_ZONE_ASSIGN_ID}}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "201" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            if [[ "$success" == "true" ]]; then
                print_pass "Zone assigned successfully"
            else
                print_fail "Failed to assign zone"
            fi
        elif [[ "$http_code" == "400" ]]; then
            print_fail "Zone assignment returned 400, expected 201"
            echo "Response: $body"
        else
            print_fail "Failed to assign zone (HTTP $http_code)"
        fi
    fi

    # Test 11: List group zones again
    if [[ -n "$TEST_GROUP_ID" ]]; then
        api_request_v2 "GET" "/groups/${TEST_GROUP_ID}/zones" "" 200 "List group zones after assignment" || true
    fi

    # Test 12: Unassign zone from group
    if [[ -n "$TEST_GROUP_ID" ]] && [[ -n "${TEST_ZONE_ASSIGN_ID:-}" ]]; then
        increment_test
        print_test "Unassign zone from group"
        response=$(api_request_groups DELETE "/groups/${TEST_GROUP_ID}/zones/${TEST_ZONE_ASSIGN_ID}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "200" ]]; then
            print_pass "Zone unassigned"
        else
            print_fail "Failed to unassign zone (HTTP $http_code)"
        fi
    fi

    # Test 13: Validation - missing fields
    increment_test
    print_test "Create group with missing required fields"
    response=$(api_request_groups POST "/groups" '{"description": "Missing name and perm_templ_id"}')
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "400" ]]; then
        print_pass "Validation error returned correctly"
    else
        print_fail "Expected 400, got HTTP $http_code"
    fi

    # Test 14: Get non-existent group
    api_request_v2 "GET" "/groups/999999" "" 404 "Get non-existent group" || true

    # Test 15: Delete group (cleanup)
    if [[ -n "$TEST_GROUP_ID" ]]; then
        increment_test
        print_test "Delete group"
        response=$(api_request_groups DELETE "/groups/${TEST_GROUP_ID}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "200" ]]; then
            local success=$(echo "$body" | jq -r '.success')
            if [[ "$success" == "true" ]]; then
                print_pass "Group deleted successfully"
            else
                print_fail "Failed to delete group"
            fi
        else
            print_fail "Failed to delete group (HTTP $http_code)"
        fi
    fi

    # Cleanup: delete the test zone created for assignment
    if [[ -n "${TEST_ZONE_ASSIGN_ID:-}" ]]; then
        curl -s -X DELETE -H "X-API-Key: $API_KEY" \
            "${API_BASE_URL}/api/v2/zones/${TEST_ZONE_ASSIGN_ID}" >/dev/null 2>&1 || true
    fi

    print_info "Groups API tests completed"
}

##############################################################################
# Test: Group Listing (q filter, sort, paging)
##############################################################################

cleanup_existing_group_listing_test_data() {
    # The listing tests assert exact counts, so leftovers of an aborted run must go first
    local id
    for id in $(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/groups" 2>/dev/null \
        | jq -r '.data.groups[]? | select(.name | IN("glist-alpha", "glist-beta")) | .id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/groups/${id}" >/dev/null 2>&1 || true
    done
    for id in $(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/zones" 2>/dev/null \
        | jq -r '.data.zones[]? | select(.name | IN("glist-a.example.com", "glist-b.example.com")) | .id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/zones/${id}" >/dev/null 2>&1 || true
    done
    for id in $(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/users" 2>/dev/null \
        | jq -r '.data.users[]? | select(.username == "glist_member") | .user_id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/users/${id}" >/dev/null 2>&1 || true
    done
}

test_group_listing() {
    print_section "Group Listing Tests (q filter, sort, paging)"

    cleanup_existing_group_listing_test_data

    local alpha_id beta_id zone_a zone_b member_id
    if api_request_v2 "POST" "/groups" '{"name":"glist-alpha","description":"Listing ops group","perm_templ_id":6}' 201 "Create group for listing tests"; then
        alpha_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.group.id')
    else
        print_fail "Failed to create group - skipping group listing tests"
        return 1
    fi
    if api_request_v2 "POST" "/groups" '{"name":"glist-beta","description":"Listing web group","perm_templ_id":6}' 201 "Create second group for listing tests"; then
        beta_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.group.id')
    fi
    if api_request_v2 "POST" "/zones" '{"name":"glist-b.example.com","type":"MASTER"}' 201 "Create zone for group listing tests"; then
        zone_b=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    if api_request_v2 "POST" "/zones" '{"name":"glist-a.example.com","type":"MASTER"}' 201 "Create second zone for group listing tests"; then
        zone_a=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    if api_request_v2 "POST" "/users" '{"username":"glist_member","password":"SecureTestPass1234","fullname":"Listing Member","email":"glist@example.com","description":"","perm_templ":1,"active":true}' 201 "Create user for group listing tests"; then
        member_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')
    fi
    api_request_v2 "POST" "/groups/${alpha_id}/zones" "{\"zone_id\":${zone_b}}" 201 "Assign zone to group"
    api_request_v2 "POST" "/groups/${alpha_id}/zones" "{\"zone_id\":${zone_a}}" 201 "Assign second zone to group"
    api_request_v2 "POST" "/groups/${alpha_id}/members" "{\"user_id\":${member_id}}" 201 "Add member to group"
    local admin_id
    admin_id=$(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/users?username=admin" 2>/dev/null | jq -r '.data.users[0]?.user_id // empty')
    api_request_v2 "POST" "/groups/${alpha_id}/members" "{\"user_id\":${admin_id}}" 201 "Add admin to group"

    # Group list
    api_request_v2 "GET" "/groups?q=GLIST-" "" 200 "Filter groups by name substring"
    assert_json "q finds both listing groups" "$LAST_RESPONSE_BODY" '.data.groups | length' "2"
    assert_json "No pagination without per_page" "$LAST_RESPONSE_BODY" 'has("pagination")' "false"
    api_request_v2 "GET" "/groups?q=web%20group" "" 200 "Filter groups by description"
    assert_json "Description filter finds one group" "$LAST_RESPONSE_BODY" '.data.groups | map(.name) | join(",")' "glist-beta"
    api_request_v2 "GET" "/groups?q=glist-&sort=name:desc&per_page=1&page=2" "" 200 "Second page of groups by name desc"
    assert_json "Second page holds glist-alpha" "$LAST_RESPONSE_BODY" '.data.groups | map(.name) | join(",")' "glist-alpha"
    assert_json "Group pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    assert_json "Counts are filled on a paged list" "$LAST_RESPONSE_BODY" '.data.groups[0].zone_count' "2"
    api_request_v2 "GET" "/groups?q=glist-&sort=zone_count:asc" "" 200 "Sort groups by zone count"
    assert_json "Group without zones first, unlike the name order" "$LAST_RESPONSE_BODY" '.data.groups | map(.name) | join(",")' "glist-beta,glist-alpha"
    api_request_v2 "GET" "/groups?sort=perm_templ_id" "" 400 "Reject unknown group sort field"

    # Members and zones of a group
    api_request_v2 "GET" "/groups/${alpha_id}/members?q=GLIST" "" 200 "Filter group members"
    assert_json "q finds the listing member" "$LAST_RESPONSE_BODY" '.data.members | map(.username) | join(",")' "glist_member"
    # Both directions, since both members may join in the same second and tie in the default order
    api_request_v2 "GET" "/groups/${alpha_id}/members?sort=username:asc&per_page=1" "" 200 "First page of members by username asc"
    assert_json "admin sorts first ascending" "$LAST_RESPONSE_BODY" '.data.members[0].username' "admin"
    assert_json "Member pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    api_request_v2 "GET" "/groups/${alpha_id}/members?sort=username:desc&per_page=1" "" 200 "First page of members by username desc"
    assert_json "glist_member sorts first descending" "$LAST_RESPONSE_BODY" '.data.members[0].username' "glist_member"
    api_request_v2 "GET" "/groups/${alpha_id}/members?sort=password" "" 400 "Reject unknown member sort field"
    api_request_v2 "GET" "/groups/${alpha_id}/zones?q=GLIST-A" "" 200 "Filter group zones"
    assert_json "q finds one zone" "$LAST_RESPONSE_BODY" '.data.zones | map(.zone_name) | join(",")' "glist-a.example.com"
    api_request_v2 "GET" "/groups/${alpha_id}/zones?sort=zone_name:asc&per_page=1&page=2" "" 200 "Second page of group zones by name asc"
    assert_json "Second page ascending holds glist-b" "$LAST_RESPONSE_BODY" '.data.zones | map(.zone_name) | join(",")' "glist-b.example.com"
    assert_json "Zone pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    api_request_v2 "GET" "/groups/${alpha_id}/zones?sort=zone_name:desc&per_page=1&page=2" "" 200 "Second page of group zones by name desc"
    assert_json "Second page descending holds glist-a" "$LAST_RESPONSE_BODY" '.data.zones | map(.zone_name) | join(",")' "glist-a.example.com"
    api_request_v2 "GET" "/groups/${alpha_id}/zones?sort=owner" "" 400 "Reject unknown group zone sort field"

    cleanup_existing_group_listing_test_data
}

##############################################################################
# Test: Zone Templates API
##############################################################################

cleanup_existing_test_templates() {
    # Remove any test zone templates from previous runs
    local templates
    templates=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/zone-templates" 2>/dev/null)

    local test_names=("API Test Template" "Updated API Test Template")

    for name in "${test_names[@]}"; do
        local template_id
        template_id=$(echo "$templates" | jq -r ".data.templates[]? | select(.name == \"$name\") | .id" 2>/dev/null)
        if [[ -n "$template_id" ]]; then
            curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
                "${API_BASE_URL}/api/v2/zone-templates/${template_id}" >/dev/null 2>&1 || true
        fi
    done
}

test_zone_templates() {
    print_section "Zone Templates API Tests"

    cleanup_existing_test_templates

    # Test 1: List zone templates
    api_request_v2 "GET" "/zone-templates" "" 200 "List zone templates"

    # Test 2: Create zone template
    local template_data='{"name": "API Test Template", "description": "Template created via API test"}'
    if api_request_v2 "POST" "/zone-templates" "$template_data" 201 "Create zone template"; then
        TEST_ZONE_TEMPLATE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
        print_info "Created zone template ID: $TEST_ZONE_TEMPLATE_ID"
    else
        print_fail "Failed to create zone template - skipping remaining template tests"
        return 1
    fi

    # Test 3: Get zone template details (should include auto-created SOA record)
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}" "" 200 "Get zone template details"

        increment_test
        if [[ "$LAST_RESPONSE_BODY" =~ "SOA" ]]; then
            print_pass "Zone template includes auto-created SOA record"
        else
            print_fail "Zone template missing auto-created SOA record"
        fi
    fi

    # Test 4: List zone template records
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records" "" 200 "List zone template records"
    fi

    # Test 5: Add record to zone template
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        local record_data='{"name": "[ZONE]", "type": "A", "content": "192.168.1.1", "ttl": 3600, "priority": 0}'
        if api_request_v2 "POST" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records" "$record_data" 201 "Add record to zone template"; then
            TEST_ZONE_TEMPLATE_RECORD_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
            print_info "Created template record ID: $TEST_ZONE_TEMPLATE_RECORD_ID"
        fi
    fi

    # Test 6: Get specific template record
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]] && [[ -n "$TEST_ZONE_TEMPLATE_RECORD_ID" ]]; then
        api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records/${TEST_ZONE_TEMPLATE_RECORD_ID}" "" 200 "Get specific template record"
    fi

    # Test 7: Update template record
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]] && [[ -n "$TEST_ZONE_TEMPLATE_RECORD_ID" ]]; then
        local update_record_data='{"name": "[ZONE]", "type": "A", "content": "192.168.1.2", "ttl": 7200, "priority": 0}'
        api_request_v2 "PUT" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records/${TEST_ZONE_TEMPLATE_RECORD_ID}" "$update_record_data" 200 "Update template record"
    fi

    # Test 7b: TXT template record round-trip returns unquoted content (issue #1373)
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        local txt_record_id=""
        local txt_record_data='{"name": "[ZONE]", "type": "TXT", "content": "\"v=spf1 -all\"", "ttl": 3600, "priority": 0}'
        if api_request_v2 "POST" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records" "$txt_record_data" 201 "Add TXT record to zone template"; then
            txt_record_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
        fi

        if [[ -n "$txt_record_id" ]]; then
            api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records/${txt_record_id}" "" 200 "Get TXT template record"
            assert_json "TXT template record content is unquoted on get" "$LAST_RESPONSE_BODY" ".data.record.content" "v=spf1 -all"

            api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records" "" 200 "List records with TXT template record"
            assert_json "TXT template record content is unquoted on list" "$LAST_RESPONSE_BODY" ".data.records[] | select(.id == ${txt_record_id}) | .content" "v=spf1 -all"

            api_request_v2 "GET" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}" "" 200 "Get template details with TXT record"
            assert_json "TXT template record content is unquoted in template details" "$LAST_RESPONSE_BODY" ".data.template.records[] | select(.id == ${txt_record_id}) | .content" "v=spf1 -all"

            api_request_v2 "DELETE" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records/${txt_record_id}" "" 200 "Delete TXT template record"
        fi
    fi

    # Test 8: Update zone template
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        local update_data='{"name": "Updated API Test Template", "description": "Updated via API test"}'
        api_request_v2 "PUT" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}" "$update_data" 200 "Update zone template"
    fi

    # Test 9: Create zone using template ID
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        local zone_with_template="{\"name\":\"template-zone-test.example.com\",\"type\":\"MASTER\",\"template\":${TEST_ZONE_TEMPLATE_ID}}"
        api_request_v2 "POST" "/zones" "$zone_with_template" 201 "Create zone using template ID"

        if [[ "$LAST_RESPONSE_CODE" -eq 201 ]]; then
            local template_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
            if [[ -n "$template_zone_id" ]]; then
                print_info "Created zone with template, zone ID: $template_zone_id"
                # Cleanup the zone
                curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
                    "${API_BASE_URL}/api/v2/zones/${template_zone_id}" >/dev/null 2>&1 || true
            fi
        fi
    fi

    # Test 10: Create zone with invalid template ID (should fail, no orphan)
    local bad_template_zone='{"name":"bad-template-test.example.com","type":"MASTER","template":999999}'
    api_request_v2 "POST" "/zones" "$bad_template_zone" 404 "Reject zone creation with non-existent template ID" || true

    # Test 10b: Create zone with string template name (should fail, must be numeric ID)
    local name_template_zone='{"name":"name-template-test.example.com","type":"MASTER","template":"blockTemplate"}'
    api_request_v2 "POST" "/zones" "$name_template_zone" 400 "Reject zone creation with string template name" || true

    # Test 10c: soa_edit_api is validated, unlike the web form which ignores unknown values
    local bad_soa_edit_api='{"name":"bad-soa-edit-api.example.com","type":"MASTER","soa_edit_api":"NOPE"}'
    api_request_v2 "POST" "/zones" "$bad_soa_edit_api" 400 "Reject zone creation with unknown soa_edit_api" || true

    local nonstring_soa_edit_api='{"name":"nonstring-soa-edit-api.example.com","type":"MASTER","soa_edit_api":5}'
    api_request_v2 "POST" "/zones" "$nonstring_soa_edit_api" 400 "Reject non-string soa_edit_api" || true

    # Test 10d: a valid choice is accepted and stored as zone metadata
    local soa_edit_api_zone='{"name":"soa-edit-api-test.example.com","type":"MASTER","soa_edit_api":"INCREASE"}'
    if api_request_v2 "POST" "/zones" "$soa_edit_api_zone" 201 "Create zone with soa_edit_api"; then
        local soa_zone_id
        soa_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        if [[ -n "$soa_zone_id" ]]; then
            api_request_v2 "GET" "/zones/${soa_zone_id}/metadata/SOA-EDIT-API" "" 200 "Read back SOA-EDIT-API metadata" || true
            if ! echo "$LAST_RESPONSE_BODY" | grep -q "INCREASE"; then
                print_fail "soa_edit_api was not persisted as SOA-EDIT-API metadata"
            fi
        fi
    fi

    # Test 10e: OFF is a valid choice that disables the policy
    local soa_off_zone='{"name":"soa-edit-api-off.example.com","type":"MASTER","soa_edit_api":"OFF"}'
    api_request_v2 "POST" "/zones" "$soa_off_zone" 201 "Create zone with soa_edit_api=OFF" || true

    # Test 11: Duplicate template name
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        local dup_data='{"name": "Updated API Test Template", "description": "Duplicate name test"}'
        api_request_v2 "POST" "/zone-templates" "$dup_data" 409 "Reject duplicate template name"
    fi

    # Test 12: Create template with missing fields
    local missing_fields='{"name": "Incomplete"}'
    api_request_v2 "POST" "/zone-templates" "$missing_fields" 400 "Reject template with missing fields"

    # Test 13: Get non-existent template
    api_request_v2 "GET" "/zone-templates/999999" "" 404 "Get non-existent template returns 404"

    # Test 14: Delete template record
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]] && [[ -n "$TEST_ZONE_TEMPLATE_RECORD_ID" ]]; then
        api_request_v2 "DELETE" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}/records/${TEST_ZONE_TEMPLATE_RECORD_ID}" "" 200 "Delete template record"
    fi

    # Test 15: Delete zone template
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        api_request_v2 "DELETE" "/zone-templates/${TEST_ZONE_TEMPLATE_ID}" "" 200 "Delete zone template"
        TEST_ZONE_TEMPLATE_ID=""
    fi

    # Test 16: Delete non-existent template
    api_request_v2 "DELETE" "/zone-templates/999999" "" 404 "Delete non-existent template returns 404"

    print_info "Zone Templates API tests completed"
}

##############################################################################
# Test: Permission Listing (q filter, sort, paging)
##############################################################################

test_permission_listing() {
    print_section "Permission Listing Tests (q filter, sort, paging)"

    # The permission catalogue is fixed and the default templates are seeded, so no test data is needed
    api_request_v2 "GET" "/permissions" "" 200 "List permissions without the new parameters"
    assert_json "No pagination without per_page" "$LAST_RESPONSE_BODY" 'has("pagination")' "false"
    local total
    total=$(echo "$LAST_RESPONSE_BODY" | jq '.data.permissions | length')

    api_request_v2 "GET" "/permissions?q=UEBERUSER" "" 200 "Filter permissions by name"
    assert_json "q finds user_is_ueberuser" "$LAST_RESPONSE_BODY" '.data.permissions | map(.name) | join(",")' "user_is_ueberuser"
    api_request_v2 "GET" "/permissions?sort=name:desc&per_page=5&page=1" "" 200 "First page of permissions by name desc"
    assert_json "Permission pagination total counts the catalogue" "$LAST_RESPONSE_BODY" '.pagination.total' "$total"
    assert_json "Names descend" "$LAST_RESPONSE_BODY" '[.data.permissions[].name] == ([.data.permissions[].name] | sort | reverse)' "true"
    api_request_v2 "GET" "/permissions?sort=descr" "" 400 "Reject unknown permission sort field"

    api_request_v2 "GET" "/permission-templates?type=group" "" 200 "Filter permission templates by type"
    assert_json "The seeded group templates exist" "$LAST_RESPONSE_BODY" '.data.templates | length > 0' "true"
    assert_json "Only group templates" "$LAST_RESPONSE_BODY" '[.data.templates[].template_type] | unique | join(",")' "group"
    api_request_v2 "GET" "/permission-templates?q=administrator&type=user" "" 200 "Filter permission templates by name"
    assert_json "q finds the Administrator template" "$LAST_RESPONSE_BODY" '.data.templates | map(.name) | index("Administrator") != null' "true"
    api_request_v2 "GET" "/permission-templates?sort=template_type,name&per_page=1" "" 200 "First page of permission templates"
    assert_json "Group templates sort before user templates" "$LAST_RESPONSE_BODY" '.data.templates[0].template_type' "group"
    api_request_v2 "GET" "/permission-templates?type=admins" "" 400 "Reject unknown permission template type"
    api_request_v2 "GET" "/permission-templates?sort=owner" "" 400 "Reject unknown permission template sort field"
}

##############################################################################
# Test: Zone create reports hidden parent records (gh #1641)
##############################################################################

cleanup_existing_shadow_test_zones() {
    local id
    for id in $(curl -s -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/zones" 2>/dev/null \
        | jq -r '.data.zones[]? | select(.name | IN("shadow-test.example.com", "sub.shadow-test.example.com", "other.shadow-test.example.com")) | .id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/zones/${id}" >/dev/null 2>&1 || true
    done
}

test_zone_create_shadowed_records() {
    print_section "Zone Create Shadowed Records Tests (gh #1641)"

    cleanup_existing_shadow_test_zones

    local parent_id sub_id other_id
    if api_request_v2 "POST" "/zones" '{"name":"shadow-test.example.com","type":"MASTER"}' 201 "Create parent zone"; then
        parent_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    else
        print_fail "Failed to create parent zone - skipping shadowed record tests"
        return 1
    fi
    assert_json "A zone without a parent reports nothing hidden" "$LAST_RESPONSE_BODY" '.data | has("shadowed_records")' "false"
    api_request_v2 "PUT" "/zones/${parent_id}/rrsets" '{"name":"www.sub","type":"A","ttl":300,"records":[{"content":"192.0.2.10","disabled":false}]}' 200 "Add a record the subzone will hide"

    if api_request_v2 "POST" "/zones" '{"name":"sub.shadow-test.example.com","type":"MASTER"}' 201 "Create subzone under the record"; then
        sub_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    assert_json "The parent zone is named" "$LAST_RESPONSE_BODY" '.data.shadowed_records.parent_zone' "shadow-test.example.com"
    assert_json "The hidden record is listed" "$LAST_RESPONSE_BODY" '[.data.shadowed_records.records[] | select(.name == "www.sub.shadow-test.example.com") | .type] | join(",")' "A"

    if api_request_v2 "POST" "/zones" '{"name":"other.shadow-test.example.com","type":"MASTER"}' 201 "Create subzone that hides nothing"; then
        other_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    assert_json "A subzone that hides nothing reports nothing" "$LAST_RESPONSE_BODY" '.data | has("shadowed_records")' "false"

    local id
    for id in "$sub_id" "$other_id" "$parent_id"; do
        if [[ -n "$id" ]]; then
            api_request_v2 "DELETE" "/zones/${id}" "" 204 "Delete shadowed record test zone" || true
        fi
    done
}

##############################################################################
# Test: Zone Template Listing (q filter, sort, paging)
##############################################################################

cleanup_existing_template_listing_test_data() {
    # The listing tests assert exact counts, so leftovers of an aborted run must go first
    local id
    for id in $(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/zone-templates" 2>/dev/null \
        | jq -r '.data.templates[]? | select(.name | IN("tlist-alpha", "tlist-beta")) | .id' 2>/dev/null); do
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
            "${API_BASE_URL}/api/v2/zone-templates/${id}" >/dev/null 2>&1 || true
    done
}

test_zone_template_listing() {
    print_section "Zone Template Listing Tests (q filter, sort, paging)"

    cleanup_existing_template_listing_test_data

    local alpha_id beta_id
    if api_request_v2 "POST" "/zone-templates" '{"name":"tlist-alpha","description":"Listing mail setup"}' 201 "Create template for listing tests"; then
        alpha_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
    else
        print_fail "Failed to create template - skipping template listing tests"
        return 1
    fi
    if api_request_v2 "POST" "/zone-templates" '{"name":"tlist-beta","description":"Listing web setup"}' 201 "Create second template for listing tests"; then
        beta_id=$(extract_json_field "$LAST_RESPONSE_BODY" "id")
    fi

    # Template list
    api_request_v2 "GET" "/zone-templates?q=TLIST-" "" 200 "Filter templates by name substring"
    assert_json "q finds both listing templates" "$LAST_RESPONSE_BODY" '.data.templates | length' "2"
    assert_json "No pagination without per_page" "$LAST_RESPONSE_BODY" 'has("pagination")' "false"
    api_request_v2 "GET" "/zone-templates?q=web%20setup" "" 200 "Filter templates by description"
    assert_json "Description filter finds one template" "$LAST_RESPONSE_BODY" '.data.templates | map(.name) | join(",")' "tlist-beta"
    api_request_v2 "GET" "/zone-templates?q=tlist-&sort=name:desc&per_page=1&page=2" "" 200 "Second page of templates by name desc"
    assert_json "Second page holds tlist-alpha" "$LAST_RESPONSE_BODY" '.data.templates | map(.name) | join(",")' "tlist-alpha"
    assert_json "Template pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "2"
    api_request_v2 "GET" "/zone-templates?sort=owner" "" 400 "Reject unknown template sort field"

    # Template records
    local base="/zone-templates/${alpha_id}/records"
    api_request_v2 "POST" "$base" '{"name":"[ZONE]","type":"MX","content":"mx2.[ZONE]","ttl":3600,"priority":20}' 201 "Add MX template record"
    api_request_v2 "POST" "$base" '{"name":"[ZONE]","type":"MX","content":"mx1.[ZONE]","ttl":3600,"priority":10}' 201 "Add second MX template record"
    api_request_v2 "POST" "$base" '{"name":"www.[ZONE]","type":"A","content":"192.0.2.10","ttl":300,"priority":0}' 201 "Add A template record"
    api_request_v2 "POST" "$base" '{"name":"[ZONE]","type":"MX","content":"mx3.[ZONE]","ttl":3600,"priority":30}' 201 "Add third MX template record"

    api_request_v2 "GET" "${base}?type=mx&sort=priority" "" 200 "Filter template records by type, sort by priority"
    assert_json "MX records sorted by priority" "$LAST_RESPONSE_BODY" '.data.records | map(.content) | join(",")' "mx1.[ZONE],mx2.[ZONE],mx3.[ZONE]"
    api_request_v2 "GET" "${base}?name=WWW" "" 200 "Filter template records by name"
    assert_json "Name filter finds the A record" "$LAST_RESPONSE_BODY" '.data.records | map(.type) | join(",")' "A"
    api_request_v2 "GET" "${base}?content=mx1" "" 200 "Filter template records by content"
    assert_json "Content filter finds one record" "$LAST_RESPONSE_BODY" '.data.records | length' "1"
    api_request_v2 "GET" "${base}?type=MX&sort=priority:desc&per_page=1" "" 200 "First page of MX records by priority desc"
    assert_json "Highest priority first" "$LAST_RESPONSE_BODY" '.data.records[0].content' "mx3.[ZONE]"
    assert_json "Template record pagination total" "$LAST_RESPONSE_BODY" '.pagination.total' "3"
    api_request_v2 "GET" "${base}?sort=prio" "" 400 "Reject unknown template record sort field"

    local id
    for id in "$alpha_id" "$beta_id"; do
        if [[ -n "$id" ]]; then
            api_request_v2 "DELETE" "/zone-templates/${id}" "" 200 "Delete listing test template" || true
        fi
    done
}

##############################################################################
# Test: Zone Owners API
##############################################################################

cleanup_existing_test_owner_user() {
    local user_id
    user_id=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r '.data.users[]? | select(.username == "zone_owner_test_user") | .user_id' 2>/dev/null)
    if [[ -n "$user_id" ]]; then
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
            "${API_BASE_URL}/api/v2/users/${user_id}" >/dev/null 2>&1 || true
    fi
}

test_zone_owners() {
    print_section "Zone Owners API Tests"

    cleanup_existing_test_owner_user

    # Prerequisites: Create test user and test zone
    print_info "Creating test user for zone owner tests..."
    local user_data='{"username":"zone_owner_test_user","password":"SecurePass1234","fullname":"Zone Owner Test","email":"zone_owner_test@example.com","description":"Test user for zone owner API tests","perm_templ":1,"active":true}'

    if api_request_v2 "POST" "/users" "$user_data" 201 "Create test user for owners"; then
        TEST_OWNER_USER_ID=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')
        print_info "Created test user ID: $TEST_OWNER_USER_ID"
    else
        print_fail "Failed to create test user - skipping zone owner tests"
        return 1
    fi

    print_info "Creating test zone for zone owner tests..."
    local zone_data='{"name":"owner-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create test zone for owners"; then
        TEST_OWNER_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $TEST_OWNER_ZONE_ID"
    else
        print_fail "Failed to create test zone - skipping zone owner tests"
        return 1
    fi

    # Test 1: List zone owners
    api_request_v2 "GET" "/zones/${TEST_OWNER_ZONE_ID}/owners" "" 200 "List zone owners"

    # Test 2: Verify initial owner exists
    assert_json_exists "Zone owners response contains user data" "$LAST_RESPONSE_BODY" '.data.owners[0].user_id'

    # Test 3: Add test user as owner
    increment_test
    print_test "Add owner to zone"
    local response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" "{\"user_id\": ${TEST_OWNER_USER_ID}}")
    local http_code=$(echo "$response" | tail -n1)
    local body=$(echo "$response" | sed '$d')

    if [[ "$http_code" == "201" ]]; then
        local success=$(echo "$body" | jq -r '.success')
        if [[ "$success" == "true" ]]; then
            print_pass "Owner added successfully"
        else
            print_fail "Failed to add owner"
        fi
    else
        print_fail "Failed to add owner (HTTP $http_code)"
    fi

    # Test 4: List owners after addition
    api_request_v2 "GET" "/zones/${TEST_OWNER_ZONE_ID}/owners" "" 200 "List zone owners after addition"

    # Test 5: Verify new owner appears in list
    increment_test
    local owner_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.owners | length' 2>/dev/null)
    if [[ $owner_count -ge 2 ]]; then
        print_pass "Zone now has multiple owners ($owner_count)"
    else
        print_fail "Expected at least 2 owners, found $owner_count"
    fi

    # Test 6: Add duplicate owner (should return 409)
    increment_test
    print_test "Add duplicate owner (should fail)"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" "{\"user_id\": ${TEST_OWNER_USER_ID}}")
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "409" ]]; then
        print_pass "Duplicate owner correctly rejected (409)"
    else
        print_fail "Expected 409 for duplicate owner, got HTTP $http_code"
    fi

    # Test 7: Add non-existent user as owner (should return 404)
    increment_test
    print_test "Add non-existent user as owner"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" '{"user_id": 999999}')
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "404" ]]; then
        print_pass "Non-existent user correctly rejected (404)"
    else
        print_fail "Expected 404 for non-existent user, got HTTP $http_code"
    fi

    # Test 8: Add owner with missing user_id (should return 400)
    increment_test
    print_test "Add owner with missing user_id"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" '{}')
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "400" ]]; then
        print_pass "Missing user_id correctly rejected (400)"
    else
        print_fail "Expected 400 for missing user_id, got HTTP $http_code"
    fi

    # Remove test user owner first so batch add can re-add them
    api_request_groups DELETE "/zones/${TEST_OWNER_ZONE_ID}/owners/${TEST_OWNER_USER_ID}" >/dev/null 2>&1 || true

    # Test 8b: Batch add owners using user_ids
    increment_test
    print_test "Batch add owners using user_ids"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" "{\"user_ids\": [${TEST_OWNER_USER_ID}, ${ADMIN_USER_ID}]}")
    http_code=$(echo "$response" | tail -n1)
    body=$(echo "$response" | sed '$d')

    if [[ "$http_code" == "201" ]]; then
        local added_count=$(echo "$body" | jq -r '.data.added | length')
        local skipped_count=$(echo "$body" | jq -r '.data.skipped | length')
        if [[ "$added_count" -ge 1 ]]; then
            print_pass "Batch add owners returned 201 (added: $added_count, skipped: $skipped_count)"
        else
            print_fail "Expected at least 1 added, got added=$added_count skipped=$skipped_count"
        fi
    else
        print_fail "Expected 201 for batch add, got HTTP $http_code"
    fi

    # Test 8c: Batch add with already assigned users (should skip them)
    increment_test
    print_test "Batch add with already assigned owners (skipped)"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" "{\"user_ids\": [${TEST_OWNER_USER_ID}, ${ADMIN_USER_ID}]}")
    http_code=$(echo "$response" | tail -n1)
    body=$(echo "$response" | sed '$d')

    # Nothing added (all already assigned) is a plain 200, not a 201 Created.
    if [[ "$http_code" == "200" ]]; then
        local skipped=$(echo "$body" | jq -r '.data.skipped | length')
        local added=$(echo "$body" | jq -r '.data.added | length')
        if [[ "$added" == "0" && "$skipped" -ge 1 ]]; then
            print_pass "All users correctly skipped as already assigned"
        else
            print_fail "Expected 0 added and skipped >= 1, got added=$added skipped=$skipped"
        fi
    else
        print_fail "Expected 200 for batch add with nothing added, got HTTP $http_code"
    fi

    # Test 8d: Batch add with non-existent users (reports not_found)
    increment_test
    print_test "Batch add with non-existent users"
    response=$(api_request_groups POST "/zones/${TEST_OWNER_ZONE_ID}/owners" '{"user_ids": [999998, 999999]}')
    http_code=$(echo "$response" | tail -n1)
    body=$(echo "$response" | sed '$d')

    # All users not found means nothing was created: expect 200, not 201.
    if [[ "$http_code" == "200" ]]; then
        local not_found=$(echo "$body" | jq -r '.data.not_found | length')
        if [[ "$not_found" == "2" ]]; then
            print_pass "Non-existent users correctly reported in not_found ($not_found)"
        else
            print_fail "Expected 2 not_found, got $not_found"
        fi
    else
        print_fail "Expected 200 for batch add with nothing added, got HTTP $http_code"
    fi

    # Test 9: Remove owner from zone
    increment_test
    print_test "Remove owner from zone"
    response=$(api_request_groups DELETE "/zones/${TEST_OWNER_ZONE_ID}/owners/${TEST_OWNER_USER_ID}")
    http_code=$(echo "$response" | tail -n1)
    body=$(echo "$response" | sed '$d')

    if [[ "$http_code" == "200" ]]; then
        local success=$(echo "$body" | jq -r '.success')
        if [[ "$success" == "true" ]]; then
            print_pass "Owner removed successfully"
        else
            print_fail "Failed to remove owner"
        fi
    else
        print_fail "Failed to remove owner (HTTP $http_code)"
    fi

    # Test 10: List owners after removal
    api_request_v2 "GET" "/zones/${TEST_OWNER_ZONE_ID}/owners" "" 200 "List zone owners after removal"

    # Test 11: Remove non-existent owner (should return 404)
    increment_test
    print_test "Remove non-existent owner"
    response=$(api_request_groups DELETE "/zones/${TEST_OWNER_ZONE_ID}/owners/999999")
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "404" ]]; then
        print_pass "Non-existent owner correctly returns 404"
    else
        print_fail "Expected 404 for non-existent owner, got HTTP $http_code"
    fi

    # Test 12: List owners of non-existent zone (should return 404)
    api_request_v2 "GET" "/zones/999999/owners" "" 404 "List owners of non-existent zone returns 404"

    # Test 13: Add owner to non-existent zone (should return 404)
    increment_test
    print_test "Add owner to non-existent zone"
    response=$(api_request_groups POST "/zones/999999/owners" "{\"user_id\": ${ADMIN_USER_ID}}")
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "404" ]]; then
        print_pass "Add owner to non-existent zone correctly returns 404"
    else
        print_fail "Expected 404 for non-existent zone, got HTTP $http_code"
    fi

    # Test 14: Remove owner from non-existent zone (should return 404)
    increment_test
    print_test "Remove owner from non-existent zone"
    response=$(api_request_groups DELETE "/zones/999999/owners/${ADMIN_USER_ID}")
    http_code=$(echo "$response" | tail -n1)

    if [[ "$http_code" == "404" ]]; then
        print_pass "Remove owner from non-existent zone correctly returns 404"
    else
        print_fail "Expected 404 for non-existent zone, got HTTP $http_code"
    fi

    # Test 15 (regression for issue #49): orphan prevention refuses last-owner removal.
    # A freshly-created zone has exactly one owner (the API caller) and no groups,
    # so deleting that sole owner must fail with HTTP 400.
    if api_request_v2 "POST" "/zones" '{"name":"orphan-test.example.com","type":"MASTER"}' 201 "Create dedicated zone for orphan-prevention test"; then
        local orphan_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")

        increment_test
        print_test "Removing the last owner is refused (issue #49)"

        response=$(api_request_groups GET "/zones/${orphan_zone_id}/owners")
        body=$(echo "$response" | sed '$d')
        local sole_owner_id=$(echo "$body" | jq -r '.data.owners[0].user_id')

        response=$(api_request_groups DELETE "/zones/${orphan_zone_id}/owners/${sole_owner_id}")
        http_code=$(echo "$response" | tail -n1)
        body=$(echo "$response" | sed '$d')

        if [[ "$http_code" == "400" ]]; then
            local message=$(echo "$body" | jq -r '.message // ""')
            if [[ "$message" == *"last owner"* ]]; then
                print_pass "Last-owner removal refused with 400: $message"
            else
                print_fail "Got 400 but message did not mention 'last owner': $message"
            fi
        else
            print_fail "Expected 400 for last-owner removal, got HTTP $http_code (body: $body)"
        fi

        api_request_v2 "DELETE" "/zones/${orphan_zone_id}" "" 204 "Cleanup orphan-prevention test zone" || true
    fi

    print_info "Zone Owners API tests completed"
}

##############################################################################
# Cleanup Function
##############################################################################

##############################################################################
# Zone Metadata Tests
##############################################################################

TEST_METADATA_ZONE_ID=""

test_zone_metadata() {
    print_section "Zone Metadata API Tests"

    # Create test zone
    print_info "Creating test zone for metadata tests..."
    local zone_data='{"name":"metadata-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create test zone for metadata"; then
        TEST_METADATA_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $TEST_METADATA_ZONE_ID"
    else
        print_fail "Failed to create test zone - skipping metadata tests"
        return 1
    fi

    # Test 1: List metadata (initially empty or default)
    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata" "" 200 "List zone metadata"
    assert_json_exists "Metadata response has metadata array" "$LAST_RESPONSE_BODY" '.data.metadata'

    # Test 2: Set metadata kind (single value)
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" '{"values":["1"]}' 200 "Set single-value metadata (IXFR)"

    # Test 3: Get metadata kind
    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" "" 200 "Get metadata kind (IXFR)"

    # Verify value
    increment_test
    local ixfr_value
    ixfr_value=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.values[0]' 2>/dev/null)
    if [[ "$ixfr_value" == "1" ]]; then
        print_pass "IXFR metadata value is correct"
    else
        print_fail "Expected IXFR value '1', got '$ixfr_value'"
    fi

    # Test 4: Set multi-value metadata
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/ALLOW-AXFR-FROM" '{"values":["192.0.2.10","10.0.0.0/8"]}' 200 "Set multi-value metadata (ALLOW-AXFR-FROM)"

    # Test 5: Get multi-value metadata
    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata/ALLOW-AXFR-FROM" "" 200 "Get multi-value metadata (ALLOW-AXFR-FROM)"

    # Verify count
    increment_test
    local value_count
    value_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.values | length' 2>/dev/null)
    if [[ "$value_count" == "2" ]]; then
        print_pass "ALLOW-AXFR-FROM has 2 values"
    else
        print_fail "Expected 2 values for ALLOW-AXFR-FROM, got $value_count"
    fi

    # Test 6: List all metadata (should include both kinds)
    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata" "" 200 "List all metadata after setting values"

    increment_test
    local metadata_count
    metadata_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.metadata | length' 2>/dev/null)
    if [[ "$metadata_count" -ge 2 ]]; then
        print_pass "Metadata list contains at least 2 kinds ($metadata_count)"
    else
        print_fail "Expected at least 2 metadata kinds, got $metadata_count"
    fi

    # Test 7: Replace metadata kind (update)
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" '{"values":["0"]}' 200 "Replace metadata value (IXFR -> 0)"

    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" "" 200 "Verify replaced metadata value"

    increment_test
    ixfr_value=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.values[0]' 2>/dev/null)
    if [[ "$ixfr_value" == "0" ]]; then
        print_pass "IXFR metadata value updated to 0"
    else
        print_fail "Expected IXFR value '0', got '$ixfr_value'"
    fi

    # Test 8: Reject multiple values for single-value kind
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" '{"values":["0","1"]}' 400 "Reject multiple values for single-value kind"

    # Test 9: Reject write to a kind PowerDNS maintains itself (SOA-EDIT is writable through the zone object)
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/CATALOG-HASH" '{"values":["abc"]}' 403 "Reject write to server-managed metadata kind"

    # Test 10: Reject delete of a server-managed kind
    api_request_v2 "DELETE" "/zones/${TEST_METADATA_ZONE_ID}/metadata/CATALOG-HASH" "" 403 "Reject delete of server-managed metadata kind"

    # Test 11: Reject empty values array
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" '{"values":[]}' 400 "Reject empty values array"

    # Test 12: Reject missing values field
    api_request_v2 "PUT" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" '{}' 400 "Reject missing values field"

    # Test 13: Delete metadata kind
    api_request_v2 "DELETE" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" "" 200 "Delete metadata kind (IXFR)"

    # Test 14: Get deleted kind returns 404
    api_request_v2 "GET" "/zones/${TEST_METADATA_ZONE_ID}/metadata/IXFR" "" 404 "Get deleted metadata kind returns 404"

    # Test 15: Get metadata for non-existent zone
    api_request_v2 "GET" "/zones/999999/metadata" "" 404 "Get metadata for non-existent zone"

    # Test 16: Delete metadata kind on non-existent zone
    api_request_v2 "DELETE" "/zones/999999/metadata/IXFR" "" 404 "Delete metadata on non-existent zone"

    # Cleanup test zone
    if [[ -n "$TEST_METADATA_ZONE_ID" ]]; then
        print_info "Deleting metadata test zone $TEST_METADATA_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_METADATA_ZONE_ID" "" 204 "Delete metadata test zone" || true
        TEST_METADATA_ZONE_ID=""
    fi
}

##############################################################################
# Zone DNSSEC Tests
##############################################################################

TEST_DNSSEC_ZONE_ID=""

test_zone_dnssec() {
    print_section "Zone DNSSEC API Tests"

    print_info "Creating test zone for DNSSEC tests..."
    local zone_data='{"name":"dnssec-test.example.com","type":"MASTER"}'

    if api_request_v2 "POST" "/zones" "$zone_data" 201 "Create test zone for DNSSEC"; then
        TEST_DNSSEC_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        print_info "Created zone ID: $TEST_DNSSEC_ZONE_ID"
    else
        print_fail "Failed to create test zone - skipping DNSSEC tests"
        return 1
    fi

    # Apex NS records are required before a zone can be DNSSEC-signed.
    api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/records" \
        '{"name":"dnssec-test.example.com","type":"NS","content":"ns1.example.com"}' 201 "Add apex NS1 record"
    api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/records" \
        '{"name":"dnssec-test.example.com","type":"NS","content":"ns2.example.com"}' 201 "Add apex NS2 record"

    # Probe the status endpoint. When the PowerDNS API is not configured the
    # controller returns 501; skip the live sign/unsign checks in that case.
    local probe_code
    probe_code=$(curl -s -o /dev/null -w "%{http_code}" \
        -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        --max-time 30 \
        "${API_BASE_URL}/api/v2/zones/${TEST_DNSSEC_ZONE_ID}/dnssec")

    if [[ "$probe_code" == "501" ]]; then
        skip "DNSSEC sign/unsign tests: endpoints return 501 (PowerDNS API not configured)"
    else
        # Status on an unsigned zone
        api_request_v2 "GET" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" "" 200 "Get DNSSEC status (unsigned)"
        increment_test
        local enabled
        enabled=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.enabled' 2>/dev/null)
        if [[ "$enabled" == "false" ]]; then
            print_pass "New zone reports DNSSEC disabled"
        else
            print_fail "Expected DNSSEC disabled on new zone, got '$enabled'"
        fi

        # Enable DNSSEC
        api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" '{"enabled":true}' 200 "Enable DNSSEC"
        increment_test
        local ds_count dnskey
        enabled=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.enabled' 2>/dev/null)
        ds_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.ds_records | length' 2>/dev/null)
        dnskey=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.dnskey' 2>/dev/null)
        if [[ "$enabled" == "true" && "$ds_count" -ge 1 && -n "$dnskey" && "$dnskey" != "null" ]]; then
            print_pass "Enable returned signed status with $ds_count DS record(s) and a DNSKEY"
        else
            print_fail "Enable response incomplete (enabled=$enabled ds_records=$ds_count dnskey=$dnskey)"
        fi

        # Verify DS record fields are structured
        increment_test
        local key_tag
        key_tag=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.ds_records[0].key_tag' 2>/dev/null)
        if [[ "$key_tag" =~ ^[0-9]+$ ]]; then
            print_pass "DS record exposes a numeric key_tag ($key_tag)"
        else
            print_fail "Expected numeric key_tag in DS record, got '$key_tag'"
        fi

        # Status now reports signed with DS records
        api_request_v2 "GET" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" "" 200 "Get DNSSEC status (signed)"
        increment_test
        ds_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.ds_records | length' 2>/dev/null)
        if [[ "$ds_count" -ge 1 ]]; then
            print_pass "Signed zone status lists $ds_count DS record(s)"
        else
            print_fail "Expected DS records on signed zone, got $ds_count"
        fi

        # Re-enabling an already-signed zone is a no-op (idempotent)
        api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" '{"enabled":true}' 200 "Re-enable DNSSEC is idempotent"

        # Disable DNSSEC
        api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" '{"enabled":false}' 200 "Disable DNSSEC"
        increment_test
        enabled=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.enabled' 2>/dev/null)
        if [[ "$enabled" == "false" ]]; then
            print_pass "Disable returned unsigned status"
        else
            print_fail "Expected DNSSEC disabled after disable, got '$enabled'"
        fi

        # A zone without apex NS records must be rejected before signing
        local nons_zone_id
        if api_request_v2 "POST" "/zones" '{"name":"dnssec-nons.example.com","type":"MASTER"}' 201 "Create zone without NS records"; then
            nons_zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
            api_request_v2 "POST" "/zones/${nons_zone_id}/dnssec" '{"enabled":true}' 400 "Reject signing a zone with no apex NS records"
            api_request_v2 "DELETE" "/zones/${nons_zone_id}" "" 204 "Delete NS-less validation zone" || true
        fi
    fi

    # Validation and error paths (independent of PowerDNS API availability)
    api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" '{}' 400 "Reject missing enabled field"
    api_request_v2 "POST" "/zones/${TEST_DNSSEC_ZONE_ID}/dnssec" '{"enabled":"yes"}' 400 "Reject non-boolean enabled field"
    api_request_v2 "GET" "/zones/999999/dnssec" "" 404 "Get DNSSEC status for non-existent zone"
    api_request_v2 "POST" "/zones/999999/dnssec" '{"enabled":true}' 404 "Enable DNSSEC on non-existent zone"

    # Cleanup test zone
    if [[ -n "$TEST_DNSSEC_ZONE_ID" ]]; then
        print_info "Deleting DNSSEC test zone $TEST_DNSSEC_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_DNSSEC_ZONE_ID" "" 204 "Delete DNSSEC test zone" || true
        TEST_DNSSEC_ZONE_ID=""
    fi
}

##############################################################################
# Users CRUD Tests
##############################################################################

TEST_CRUD_USER_ID=""

test_capabilities() {
    print_section "API Capability Discovery Tests"

    api_request_v2 "GET" "/capabilities" "" 200 "Discover API capabilities"
    assert_json "Poweradmin version is a nonempty string" "$LAST_RESPONSE_BODY" '.data.version | type == "string" and length > 0' "true"
    assert_json "Features are a list of names" "$LAST_RESPONSE_BODY" '.data.features | type == "array" and all(.[]; type == "string" and length > 0)' "true"
    assert_json "Only version and features are exposed" "$LAST_RESPONSE_BODY" '.data | keys | join(",")' "features,version"
    api_request_v2 "POST" "/capabilities" "" 405 "Reject mutation of capabilities"

    local code
    code=$(curl -s -o /dev/null -w "%{http_code}" -H "Accept: application/json" --max-time 30 "${API_BASE_URL}/api/v2/capabilities")
    increment_test
    if [[ "$code" == "401" ]]; then
        print_pass "Capability discovery requires authentication"
    else
        print_fail "Expected 401 for unauthenticated discovery, got $code"
    fi
}

test_server_status() {
    print_section "Server Status API Tests"

    api_request_v2 "POST" "/server/status" "" 405 "POST on server status returns 405"
    test_server_status_access

    # 501 means the PowerDNS API is not configured; the live checks need it.
    local probe_code
    probe_code=$(curl -s -o /dev/null -w "%{http_code}" \
        -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        --max-time 30 \
        "${API_BASE_URL}/api/v2/server/status")

    if [[ "$probe_code" == "501" ]]; then
        skip "Server status live checks: endpoint returns 501 (PowerDNS API not configured)"
        return 0
    fi

    api_request_v2 "GET" "/server/status" "" 200 "Get PowerDNS server status"
    assert_json "Server reports running" "$LAST_RESPONSE_BODY" '.data.running' "true"
    assert_json_exists "Server status contains version" "$LAST_RESPONSE_BODY" '.data.version'
    assert_json_exists "Server status contains daemon_type" "$LAST_RESPONSE_BODY" '.data.daemon_type'
    assert_json "Slaves are omitted by default" "$LAST_RESPONSE_BODY" '.data | has("slaves")' "false"

    api_request_v2 "GET" "/server/status?metrics=uptime" "" 200 "Get server status filtered to one metric"
    assert_json "Metric filter returns only the requested metric" "$LAST_RESPONSE_BODY" '.data.metrics | keys | join(",")' "uptime"

    api_request_v2 "GET" "/server/status?metrics=no-such-metric" "" 200 "Get server status with a metric filter that matches nothing"
    assert_json "Metrics stay an object when none match" "$LAST_RESPONSE_BODY" '.data.metrics | type' "object"

    api_request_v2 "GET" "/server/status?include=slaves" "" 200 "Get server status including slaves"
    assert_json "Slaves are an array when requested" "$LAST_RESPONSE_BODY" '.data.slaves | type' "array"
}

# Access checks run before the PowerDNS API check, so they need no live PowerDNS.
test_server_status_access() {
    local mgr_id
    if ! mgr_id=$(db_exec "SELECT id FROM users WHERE username='manager' LIMIT 1;" 2>/dev/null); then
        skip "Server status access tests: database client or credentials not available to this runner"
        return 0
    fi
    if [[ -z "$mgr_id" ]]; then
        print_fail "Seeded user 'manager' not found - server status access tests cannot run"
        return 1
    fi
    mgr_id=$(echo "$mgr_id" | tr -d '[:space:]')
    local owner_id
    owner_id=$(db_exec "SELECT id FROM users WHERE username='admin' LIMIT 1;" 2>/dev/null | tr -d '[:space:]')

    local mgr_secret="statustest-manager-key-aaaaaaaaaaaa"
    local zone_secret="statustest-zone-key-bbbbbbbbbbbb"
    db_exec "DELETE FROM api_keys WHERE name IN ('statustest-mgr','statustest-zone');" >/dev/null 2>&1 || true
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('statustest-mgr', '$(hash_api_key "$mgr_secret")', ${mgr_id});" >/dev/null 2>&1
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('statustest-zone', '$(hash_api_key "$zone_secret")', ${owner_id});" >/dev/null 2>&1

    # The default manager template does not include server_status_view.
    api_request_v2_with_key "$mgr_secret" "GET" "/server/status" "" 403 "User without server_status_view gets 403"
    api_request_v2_with_key "$mgr_secret" "GET" "/capabilities" "" 200 "User without server_status_view can discover capabilities"

    local zone_id="" zone_key_id
    if api_request_v2 "POST" "/zones" '{"name":"status-scope.example.com","type":"MASTER"}' 201 "Create zone for the zone-scoped key"; then
        zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    zone_key_id=$(db_exec "SELECT id FROM api_keys WHERE name='statustest-zone' LIMIT 1;" 2>/dev/null | tr -d '[:space:]')
    if [[ -n "$zone_key_id" && -n "$zone_id" ]]; then
        db_exec "INSERT INTO api_key_zones (api_key_id, zone_id) VALUES (${zone_key_id}, ${zone_id});" >/dev/null 2>&1
        api_request_v2_with_key "$zone_secret" "GET" "/server/status" "" 403 "Zone-scoped admin key gets 403"
        api_request_v2_with_key "$zone_secret" "GET" "/capabilities" "" 403 "Zone-scoped key cannot access server-wide capabilities"
    fi

    db_exec "DELETE FROM api_key_zones WHERE api_key_id IN (SELECT id FROM api_keys WHERE name IN ('statustest-mgr','statustest-zone'));" >/dev/null 2>&1 || true
    db_exec "DELETE FROM api_keys WHERE name IN ('statustest-mgr','statustest-zone');" >/dev/null 2>&1 || true
    [[ -n "$zone_id" ]] && api_request_v2 "DELETE" "/zones/${zone_id}" "" 204 "Cleanup zone-scoped test zone" || true
}

test_zone_dnssec_keys() {
    print_section "Zone DNSSEC Key API Tests"

    local zone_id zone_name="dnssec-keys-test.example.com"
    if api_request_v2 "POST" "/zones" "{\"name\":\"${zone_name}\",\"type\":\"MASTER\"}" 201 "Create test zone for DNSSEC key tests"; then
        zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    else
        print_fail "Failed to create test zone - skipping DNSSEC key tests"
        return 1
    fi

    # Non-existent zone is reported before the PowerDNS API is needed
    api_request_v2 "GET" "/zones/999999/dnssec/keys" "" 404 "List keys of non-existent zone"
    api_request_v2 "POST" "/zones/999999/dnssec/rectify" "" 404 "Rectify non-existent zone"

    local probe_code
    probe_code=$(curl -s -o /dev/null -w "%{http_code}" \
        -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        --max-time 30 \
        "${API_BASE_URL}/api/v2/zones/${zone_id}/dnssec/keys")

    if [[ "$probe_code" == "501" ]]; then
        skip "DNSSEC key tests: endpoints return 501 (PowerDNS API not configured)"
    else
        api_request_v2 "POST" "/zones/${zone_id}/records" \
            "{\"name\":\"${zone_name}\",\"type\":\"NS\",\"content\":\"ns1.example.com\"}" 201 "Add apex NS1 record"
        api_request_v2 "POST" "/zones/${zone_id}/records" \
            "{\"name\":\"${zone_name}\",\"type\":\"NS\",\"content\":\"ns2.example.com\"}" 201 "Add apex NS2 record"

        # Rectify needs a signed zone
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/rectify" "" 409 "Reject rectify on unsigned zone"

        api_request_v2 "GET" "/zones/${zone_id}/dnssec/keys" "" 200 "List keys of unsigned zone"
        increment_test
        if [[ "$(echo "$LAST_RESPONSE_BODY" | jq '.data | length' 2>/dev/null)" == "0" ]]; then
            print_pass "Unsigned zone has no keys"
        else
            print_fail "Expected no keys on unsigned zone"
        fi

        # Input validation
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"algorithm":"ecdsa256","bits":256}' 400 "Reject key without type"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"foo","algorithm":"ecdsa256","bits":256}' 400 "Reject invalid key type"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"zsk","algorithm":"md5","bits":256}' 400 "Reject unsupported algorithm"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"zsk","algorithm":"ecdsa256","bits":384}' 400 "Reject algorithm/bits mismatch"
        increment_test
        if [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.message')" == "ecdsa256 requires 256 bits" ]]; then
            print_pass "Algorithm/bits error has the fixed API wording"
        else
            print_fail "Unexpected algorithm/bits error: $LAST_RESPONSE_BODY"
        fi
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"zsk","algorithm":"ecdsa256","bits":256,"active":"yes"}' 400 "Reject non-boolean active on create"

        # Add a key
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"csk","algorithm":"ecdsa256","bits":256}' 201 "Add CSK"
        local key_id
        key_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id' 2>/dev/null)
        increment_test
        if [[ "$key_id" =~ ^[0-9]+$ ]] && [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.algorithm')" == "ecdsa256" ]]; then
            print_pass "Added key $key_id is returned with its algorithm"
        else
            print_fail "Add key response incomplete: $LAST_RESPONSE_BODY"
        fi
        increment_test
        local add_body="$LAST_RESPONSE_BODY"
        if [[ "$(echo "$add_body" | jq -r '.data.active')" == "false" ]] \
            && [[ "$(echo "$add_body" | jq -r '.data.dnskey')" == 257\ 3\ 13\ * ]] \
            && [[ "$(echo "$add_body" | jq -r '.data.ds | length')" -gt 0 ]] \
            && [[ "$(echo "$add_body" | jq -r '.data.ds[0] | split(" ")[0]')" == "$(echo "$add_body" | jq -r '.data.keytag')" ]]; then
            print_pass "New CSK is inactive and carries its DNSKEY, DS and matching key tag"
        else
            print_fail "New CSK details wrong: $add_body"
        fi

        api_request_v2 "GET" "/zones/${zone_id}/dnssec/keys" "" 200 "List keys after adding one"
        increment_test
        if [[ "$(echo "$LAST_RESPONSE_BODY" | jq --argjson id "$key_id" '[.data[] | select(.id == $id)] | length')" == "1" ]]; then
            print_pass "Returned key id $key_id is the listed key"
        else
            print_fail "Key $key_id not in the key list: $LAST_RESPONSE_BODY"
        fi

        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys" '{"type":"zsk","algorithm":"ecdsa256","bits":256,"active":true}' 201 "Add active ZSK"
        local zsk_id
        zsk_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id' 2>/dev/null)
        increment_test
        if [[ "$zsk_id" != "$key_id" ]] && [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.active')" == "true" ]]; then
            print_pass "ZSK $zsk_id created active in one call"
        else
            print_fail "Expected a new active ZSK: $LAST_RESPONSE_BODY"
        fi
        api_request_v2 "DELETE" "/zones/${zone_id}/dnssec/keys/${zsk_id}" "" 200 "Delete active ZSK"

        # Import from an ISC/BIND private key (test-only ECDSA P-256 key)
        local isc_key='Private-key-format: v1.2\nAlgorithm: 13 (ECDSAP256SHA256)\nPrivateKey: 8oJBqwnnl8Tnp7LrlF26dio/Wl/qIuxVmtCCjVFqsbs=\n'
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys/import" '{"privatekey":"x"}' 400 "Reject import without type"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys/import" '{"type":"zsk","privatekey":"not a key"}' 400 "Reject import of a non-ISC key"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys/import" '{"type":"zsk","privatekey":"-----BEGIN PRIVATE KEY-----\nMIGHAgEA\n-----END PRIVATE KEY-----\n"}' 400 "Reject import of a PEM key"
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/keys/import" "{\"type\":\"zsk\",\"privatekey\":\"${isc_key}\"}" 201 "Import ZSK from ISC private key"
        local imported_id
        imported_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id' 2>/dev/null)
        increment_test
        if [[ "$imported_id" =~ ^[0-9]+$ ]] \
            && [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.algorithm')" == "ecdsa256" ]] \
            && [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.dnskey')" == 256\ 3\ 13\ * ]] \
            && [[ "$(echo "$LAST_RESPONSE_BODY" | jq '.data | has("privatekey")')" == "false" ]]; then
            print_pass "Imported key $imported_id takes its algorithm from the key and never echoes it"
        else
            print_fail "Import response wrong: $LAST_RESPONSE_BODY"
        fi
        api_request_v2 "DELETE" "/zones/${zone_id}/dnssec/keys/${imported_id}" "" 200 "Delete imported key"

        api_request_v2 "GET" "/zones/${zone_id}/dnssec/keys/${key_id}" "" 200 "Get single key"
        api_request_v2 "GET" "/zones/${zone_id}/dnssec/keys/999999" "" 404 "Get non-existent key"

        # Deactivate / activate
        api_request_v2 "PATCH" "/zones/${zone_id}/dnssec/keys/${key_id}" '{"active":"no"}' 400 "Reject non-boolean active"
        api_request_v2 "PATCH" "/zones/${zone_id}/dnssec/keys/${key_id}" '{"active":false}' 200 "Deactivate key"
        increment_test
        if [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.active')" == "false" ]]; then
            print_pass "Key reported inactive after deactivation"
        else
            print_fail "Expected inactive key after deactivation"
        fi
        api_request_v2 "PATCH" "/zones/${zone_id}/dnssec/keys/${key_id}" '{"active":true}' 200 "Activate key"

        # Rectify a signed zone
        api_request_v2 "POST" "/zones/${zone_id}/dnssec/rectify" "" 200 "Rectify signed zone"

        # Delete
        api_request_v2 "DELETE" "/zones/${zone_id}/dnssec/keys/${key_id}" "" 200 "Delete key"
        api_request_v2 "DELETE" "/zones/${zone_id}/dnssec/keys/${key_id}" "" 404 "Delete already deleted key"
    fi

    api_request_v2 "DELETE" "/zones/${zone_id}" "" 204 "Delete DNSSEC key test zone" || true
}

# A user without server_status_view and a zone-restricted admin key are both refused
test_metrics_access() {
    local mgr_id owner_id
    if ! mgr_id=$(db_exec "SELECT id FROM users WHERE username='manager' LIMIT 1;" 2>/dev/null); then
        skip "Metrics access tests: database client or credentials not available to this runner"
        return 0
    fi
    mgr_id=$(echo "$mgr_id" | tr -d '[:space:]')
    owner_id=$(db_exec "SELECT id FROM users WHERE username='admin' LIMIT 1;" 2>/dev/null | tr -d '[:space:]')
    if [[ -z "$mgr_id" || -z "$owner_id" ]]; then
        print_fail "Seeded users 'manager' and 'admin' not found - metrics access tests cannot run"
        return 1
    fi

    local mgr_secret="metricstest-manager-key-aaaaaaaaaaa"
    local zone_secret="metricstest-zone-key-bbbbbbbbbbbbb"
    db_exec "DELETE FROM api_keys WHERE name IN ('metricstest-mgr','metricstest-zone');" >/dev/null 2>&1 || true
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('metricstest-mgr', '$(hash_api_key "$mgr_secret")', ${mgr_id});" >/dev/null 2>&1
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('metricstest-zone', '$(hash_api_key "$zone_secret")', ${owner_id});" >/dev/null 2>&1
    local zone_key_id
    zone_key_id=$(db_exec "SELECT id FROM api_keys WHERE name='metricstest-zone' LIMIT 1;" 2>/dev/null | tr -d '[:space:]')
    if [[ -z "$zone_key_id" ]]; then
        print_fail "Could not create the metrics test keys - metrics access tests cannot run"
        return 1
    fi
    # Zone 0 matches no zone, which is enough to make the key zone-restricted
    db_exec "INSERT INTO api_key_zones (api_key_id, zone_id) VALUES (${zone_key_id}, 0);" >/dev/null 2>&1

    local code
    increment_test
    code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-API-Key: $mgr_secret" --max-time 30 "${API_BASE_URL}/api/metrics")
    if [[ "$code" == "403" ]]; then
        print_pass "User without server_status_view gets 403 on metrics"
    else
        print_fail "User without server_status_view should get 403 on metrics, got $code"
    fi

    increment_test
    code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-API-Key: $zone_secret" --max-time 30 "${API_BASE_URL}/api/metrics")
    if [[ "$code" == "403" ]]; then
        print_pass "Zone-restricted admin key gets 403 on metrics"
    else
        print_fail "Zone-restricted admin key should get 403 on metrics, got $code"
    fi

    db_exec "DELETE FROM api_key_zones WHERE api_key_id IN (SELECT id FROM api_keys WHERE name IN ('metricstest-mgr','metricstest-zone'));" >/dev/null 2>&1 || true
    db_exec "DELETE FROM api_keys WHERE name IN ('metricstest-mgr','metricstest-zone');" >/dev/null 2>&1 || true
}

test_metrics() {
    print_section "Metrics Endpoint Tests"

    local code
    code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-API-Key: $API_KEY" --max-time 30 "${API_BASE_URL}/api/metrics")
    if [[ "$code" == "404" ]]; then
        print_info "Metrics endpoint disabled (metrics.enabled = false) - skipping"
        return 0
    fi

    local body headers
    headers=$(mktemp)
    body=$(curl -s -D "$headers" -H "X-API-Key: $API_KEY" --max-time 30 "${API_BASE_URL}/api/metrics")

    increment_test
    if grep -qi '^content-type: text/plain; version=0.0.4' "$headers"; then
        print_pass "Metrics use the Prometheus text content type"
    else
        print_fail "Unexpected content type: $(grep -i '^content-type' "$headers")"
    fi

    # /api/metrics is one of the probe paths that never start a session
    increment_test
    if grep -qi '^set-cookie:' "$headers"; then
        print_fail "Metrics response sets a cookie: $(grep -i '^set-cookie' "$headers")"
    else
        print_pass "Metrics response opens no session"
    fi
    rm -f "$headers"

    increment_test
    if echo "$body" | grep -q '^# TYPE poweradmin_info gauge' && echo "$body" | grep -q '^poweradmin_info{version="'; then
        print_pass "Metrics contain poweradmin_info"
    else
        print_fail "poweradmin_info missing"
    fi

    increment_test
    if echo "$body" | grep -qE '^poweradmin_users\{active="true"\} [0-9]+$'; then
        print_pass "Metrics contain the user gauge"
    else
        print_fail "poweradmin_users missing"
    fi

    increment_test
    code=$(curl -s -o /dev/null -w "%{http_code}" --max-time 30 "${API_BASE_URL}/api/metrics")
    if [[ "$code" == "401" ]]; then
        print_pass "Unauthenticated metrics request answers 401"
    else
        print_fail "Unauthenticated metrics request should answer 401 with require_auth on, got $code"
    fi

    test_metrics_access
}

test_users_crud() {
    print_section "Users CRUD API Tests"

    # Test 1: List users
    api_request_v2 "GET" "/users" "" 200 "List all users"

    increment_test
    local user_count
    user_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.users | length' 2>/dev/null)
    if [[ "$user_count" -ge 1 ]]; then
        print_pass "Users list contains at least 1 user ($user_count)"
    else
        print_fail "Expected at least 1 user, got $user_count"
    fi

    # Test 2: Create user
    local create_data='{"username":"api_crud_test_user","password":"SecureTestPass1234","fullname":"API CRUD Test","email":"api_crud_test@example.com","description":"User created by API test","perm_templ":1,"active":true}'
    if api_request_v2 "POST" "/users" "$create_data" 201 "Create user"; then
        TEST_CRUD_USER_ID=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')
        print_info "Created user ID: $TEST_CRUD_USER_ID"
    fi

    # Test 3: Get user by ID
    if [[ -n "$TEST_CRUD_USER_ID" ]]; then
        api_request_v2 "GET" "/users/${TEST_CRUD_USER_ID}" "" 200 "Get user by ID"

        increment_test
        local username
        username=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user.username' 2>/dev/null)
        if [[ "$username" == "api_crud_test_user" ]]; then
            print_pass "User data matches (username: $username)"
        else
            print_fail "Expected username 'api_crud_test_user', got '$username'"
        fi

        # Test 3b: permission template is reported by ID and by name (#1330)
        increment_test
        local templ_id templ_name
        templ_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user.perm_templ' 2>/dev/null)
        templ_name=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user.perm_templ_name' 2>/dev/null)
        if [[ "$templ_id" == "1" && -n "$templ_name" && "$templ_name" != "null" ]]; then
            print_pass "User reports perm_templ $templ_id ($templ_name)"
        else
            print_fail "Expected perm_templ 1 with a name, got id '$templ_id' name '$templ_name'"
        fi

        # Test 3c: groups is present and empty for a user created without groups
        increment_test
        local group_count
        group_count=$(echo "$LAST_RESPONSE_BODY" | jq '.data.user.groups | length' 2>/dev/null)
        if [[ "$group_count" == "0" ]]; then
            print_pass "User with no memberships reports an empty groups array"
        else
            print_fail "Expected 0 groups, got '$group_count'"
        fi
    fi

    # Test 4: Update user
    if [[ -n "$TEST_CRUD_USER_ID" ]]; then
        local update_data='{"fullname":"API CRUD Updated","description":"Updated description"}'
        api_request_v2 "PUT" "/users/${TEST_CRUD_USER_ID}" "$update_data" 200 "Update user"

        # Verify update
        api_request_v2 "GET" "/users/${TEST_CRUD_USER_ID}" "" 200 "Get updated user"

        increment_test
        local fullname
        fullname=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user.fullname' 2>/dev/null)
        if [[ "$fullname" == "API CRUD Updated" ]]; then
            print_pass "User fullname updated correctly"
        else
            print_fail "Expected fullname 'API CRUD Updated', got '$fullname'"
        fi
    fi

    # Test 5: Create duplicate user (should fail)
    api_request_v2 "POST" "/users" "$create_data" 409 "Create duplicate user (should fail)"

    # Test 6: Get non-existent user
    api_request_v2 "GET" "/users/999999" "" 404 "Get non-existent user"

    # Test 7: Create user with missing required fields
    api_request_v2 "POST" "/users" '{"username":"incomplete"}' 400 "Create user with missing fields"

    # Test 8: Delete user
    if [[ -n "$TEST_CRUD_USER_ID" ]]; then
        api_request_v2 "DELETE" "/users/${TEST_CRUD_USER_ID}" "" 200 "Delete user"

        # Verify deletion
        api_request_v2 "GET" "/users/${TEST_CRUD_USER_ID}" "" 404 "Get deleted user returns 404"
        TEST_CRUD_USER_ID=""
    fi

    # Test 9: Delete non-existent user
    api_request_v2 "DELETE" "/users/999999" "" 404 "Delete non-existent user"

    test_users_group_assignment
}

# Group assignment at user-creation time (#1330)
test_users_group_assignment() {
    local group_id group_name="Viewers"
    group_id=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/groups" 2>/dev/null \
        | jq -r --arg n "$group_name" '.data.groups[]? | select(.name == $n) | .id' 2>/dev/null)

    if [[ -z "$group_id" || "$group_id" == "null" ]]; then
        print_fail "Seeded group '$group_name' not found - group-assignment tests cannot run"
        return 1
    fi

    # An ID and that same group's name in one list must collapse to a single membership
    local create_data
    create_data=$(jq -nc --argjson gid "$group_id" --arg gname "$group_name" '{
        username: "api_groups_test_user",
        password: "SecureTestPass1234",
        fullname: "API Groups Test",
        email: "api_groups_test@example.com",
        perm_templ: 1,
        active: true,
        groups: [$gid, $gname]
    }')

    local grouped_user_id=""
    if api_request_v2 "POST" "/users" "$create_data" 201 "Create user with groups by ID and name"; then
        grouped_user_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')

        increment_test
        local assigned
        assigned=$(echo "$LAST_RESPONSE_BODY" | jq '.data.groups | length' 2>/dev/null)
        if [[ "$assigned" == "1" ]]; then
            print_pass "Duplicate ID and name collapsed into one membership"
        else
            print_fail "Expected 1 assigned group, got '$assigned'"
        fi
    fi

    if [[ -n "$grouped_user_id" && "$grouped_user_id" != "null" ]]; then
        api_request_v2 "GET" "/users/${grouped_user_id}" "" 200 "Get user created with groups"

        increment_test
        local read_back
        read_back=$(echo "$LAST_RESPONSE_BODY" | jq -r --arg n "$group_name" \
            '.data.user.groups[]? | select(.name == $n) | .name' 2>/dev/null)
        if [[ "$read_back" == "$group_name" ]]; then
            print_pass "Group membership visible on user read"
        else
            print_fail "Expected group '$group_name' on user read, got '$read_back'"
        fi

        api_request_v2 "DELETE" "/users/${grouped_user_id}" "" 200 "Delete grouped test user"
    fi

    # Unknown group name is rejected before the user row is written
    local unknown_data
    unknown_data=$(jq -nc '{
        username: "api_groups_reject_user",
        password: "SecureTestPass1234",
        perm_templ: 1,
        groups: ["no-such-group-1330"]
    }')
    api_request_v2 "POST" "/users" "$unknown_data" 400 "Create user with unknown group name (should fail)"

    increment_test
    local leaked
    leaked=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null \
        | jq -r '.data.users[]? | select(.username == "api_groups_reject_user") | .user_id' 2>/dev/null)
    if [[ -z "$leaked" || "$leaked" == "null" ]]; then
        print_pass "Rejected group reference left no user behind"
    else
        print_fail "User api_groups_reject_user was created despite a bad group reference"
        curl -s -X DELETE -H "X-API-Key: $API_KEY" \
            "${API_BASE_URL}/api/v2/users/$leaked" >/dev/null 2>&1 || true
    fi

    # Name matching is exact on every backend, including MySQL's case-insensitive collation
    local case_data
    case_data=$(jq -nc --arg gname "$(echo "$group_name" | tr '[:lower:]' '[:upper:]')" '{
        username: "api_groups_case_user",
        password: "SecureTestPass1234",
        perm_templ: 1,
        groups: [$gname]
    }')
    api_request_v2 "POST" "/users" "$case_data" 400 "Create user with wrong-case group name (should fail)"

    # Non-integer, non-string entries are rejected
    api_request_v2 "POST" "/users" \
        '{"username":"api_groups_type_user","password":"SecureTestPass1234","perm_templ":1,"groups":[3.5]}' \
        400 "Create user with a non-integer group entry (should fail)"
}

cleanup_existing_test_crud_user() {
    local user_id
    user_id=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r '.data.users[]? | select(.username == "api_crud_test_user") | .user_id' 2>/dev/null)
    if [[ -n "$user_id" ]]; then
        curl -s -X DELETE -H "X-API-Key: $API_KEY" \
            "${API_BASE_URL}/api/v2/users/$user_id" >/dev/null 2>&1 || true
    fi
}

cleanup() {
    print_section "Cleanup"

    # Delete test zones
    if [[ -n "$TEST_ZONE_ID" ]]; then
        print_info "Deleting test zone $TEST_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_ZONE_ID" "" 204 "Delete test zone" || true
    fi

    if [[ -n "$TEST_SLAVE_ZONE_ID" ]]; then
        print_info "Deleting slave zone $TEST_SLAVE_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_SLAVE_ZONE_ID" "" 204 "Delete slave zone" || true
    fi

    if [[ -n "$TEST_REVERSE_ZONE_ID" && "${CREATED_REVERSE_ZONE:-false}" == "true" ]]; then
        print_info "Deleting reverse zone $TEST_REVERSE_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_REVERSE_ZONE_ID" "" 204 "Delete reverse zone" || true
    fi

    # Delete metadata test zone
    if [[ -n "$TEST_METADATA_ZONE_ID" ]]; then
        print_info "Deleting metadata test zone $TEST_METADATA_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_METADATA_ZONE_ID" "" 204 "Delete metadata test zone" || true
    fi

    # Delete zone owner test zone and user
    if [[ -n "$TEST_OWNER_ZONE_ID" ]]; then
        print_info "Deleting zone owner test zone $TEST_OWNER_ZONE_ID..."
        api_request_v2 "DELETE" "/zones/$TEST_OWNER_ZONE_ID" "" 204 "Delete zone owner test zone" || true
    fi

    if [[ -n "$TEST_OWNER_USER_ID" ]]; then
        print_info "Deleting zone owner test user $TEST_OWNER_USER_ID..."
        api_request_v2 "DELETE" "/users/$TEST_OWNER_USER_ID" "" 200 "Delete zone owner test user" || true
    fi

    # Delete test zone template if still exists
    if [[ -n "$TEST_ZONE_TEMPLATE_ID" ]]; then
        print_info "Deleting test zone template $TEST_ZONE_TEMPLATE_ID..."
        api_request_v2 "DELETE" "/zone-templates/$TEST_ZONE_TEMPLATE_ID" "" 200 "Delete test zone template" || true
    fi

    # Cleanup leftover test templates
    cleanup_existing_test_templates

    # Delete test group if still exists
    if [[ -n "$TEST_GROUP_ID" ]]; then
        print_info "Deleting test group $TEST_GROUP_ID..."
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" "${API_BASE_URL}/api/v2/groups/${TEST_GROUP_ID}" >/dev/null 2>&1 || true
    fi

    # Delete other test zones by name pattern
    print_info "Cleaning up any remaining test zones..."
    # This would require listing zones and filtering - simplified for now

    # Delete CRUD test user
    if [[ -n "$TEST_CRUD_USER_ID" ]]; then
        print_info "Deleting CRUD test user $TEST_CRUD_USER_ID..."
        api_request_v2 "DELETE" "/users/$TEST_CRUD_USER_ID" "" 200 "Delete CRUD test user" || true
    fi

    # Cleanup any remaining test groups and users
    cleanup_existing_test_groups
    cleanup_existing_test_owner_user
    cleanup_existing_test_crud_user
}

##############################################################################
# Main Test Execution
##############################################################################

cleanup_existing_test_zones() {
    # Clean up any leftover test zones from previous runs
    local test_zone_names=(
        "rrset-test.example.com"
        "ptr-test.example.com"
        "bulk-test.example.com"
        "slave-simple.example.com"
        "slave-port.example.com"
        "slave-multi.example.com"
        "slave-ipv6.example.com"
        "slave-mixed.example.com"
        "slave-no-brackets.example.com"
        "master-nomasters.example.com"
        "dup-status-test.example.com"
        "template-zone-test.example.com"
        "bad-template-test.example.com"
        "name-template-test.example.com"
        "soa-edit-api-test.example.com"
        "soa-edit-api-off.example.com"
        "owner-test.example.com"
        "metadata-test.example.com"
        "disabled-test.example.com"
        "group-assign-test.example.com"
        "change-request-test.example.com"
        "listing-test.example.com"
    )

    local all_zones
    all_zones=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/zones" 2>/dev/null)

    for zone_name in "${test_zone_names[@]}"; do
        local zone_id
        zone_id=$(echo "$all_zones" | jq -r ".data.zones[]? | select(.name==\"$zone_name\") | .id" 2>/dev/null)
        if [[ -n "$zone_id" ]]; then
            curl -s -X DELETE -H "X-API-Key: $API_KEY" \
                "${API_BASE_URL}/api/v2/zones/$zone_id" >/dev/null 2>&1 || true
        fi
    done
}

##############################################################################
# Test: Users API - use_ldap / auth_method synchronization (gh #1195)
##############################################################################

cleanup_existing_ldap_test_user() {
    local user_id
    user_id=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r '.data.users[]? | select(.username == "ldap_sync_test_user") | .user_id' 2>/dev/null)
    if [[ -n "$user_id" ]]; then
        curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
            "${API_BASE_URL}/api/v2/users/${user_id}" >/dev/null 2>&1 || true
    fi
}

test_users_ldap_sync() {
    print_section "Users API - use_ldap / auth_method sync (gh #1195)"

    cleanup_existing_ldap_test_user

    # Create user with use_ldap:true; auth_method must follow.
    local create_data='{"username":"ldap_sync_test_user","password":"InitialPass123","fullname":"LDAP Sync Test","email":"ldap_sync@example.com","perm_templ":1,"active":true,"use_ldap":true}'
    if ! api_request_v2 "POST" "/users" "$create_data" 201 "Create user with use_ldap=true"; then
        print_fail "Failed to create LDAP test user - skipping ldap sync tests"
        return 1
    fi
    local ldap_user_id
    ldap_user_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')

    # Password update on an LDAP user must be rejected; this only happens when
    # auth_method was actually persisted as 'ldap' alongside use_ldap.
    api_request_v2 "PUT" "/users/${ldap_user_id}" '{"password":"NewPass123"}' 400 "Reject password change on LDAP user"
    if [[ ! "$LAST_RESPONSE_BODY" =~ "LDAP" ]]; then
        increment_test
        print_fail "Expected LDAP-related error message, got: $LAST_RESPONSE_BODY"
    fi

    # Switch user back to SQL: the placeholder password must be replaced in the same request.
    api_request_v2 "PUT" "/users/${ldap_user_id}" '{"use_ldap":false}' 400 "Reject disabling use_ldap without a password"
    api_request_v2 "PUT" "/users/${ldap_user_id}" '{"use_ldap":false,"password":"ResetPass123"}' 200 "Disable use_ldap with a new password"
    api_request_v2 "PUT" "/users/${ldap_user_id}" '{"password":"NewPass123"}' 200 "Allow password change after disabling LDAP"

    api_request_v2 "DELETE" "/users/${ldap_user_id}" "" 200 "Delete LDAP test user"
}

##############################################################################
# Test: Users API - perm_templ validation on create/update (gh #1219)
##############################################################################

cleanup_existing_perm_templ_test_users() {
    local usernames=("perm_templ_valid_user" "perm_templ_omitted_user")
    for uname in "${usernames[@]}"; do
        local user_id
        user_id=$(curl -s -H "X-API-Key: ${API_KEY}" -H "Accept: application/json" \
            "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r ".data.users[]? | select(.username == \"${uname}\") | .user_id" 2>/dev/null)
        if [[ -n "$user_id" ]]; then
            curl -s -X DELETE -H "X-API-Key: ${API_KEY}" \
                "${API_BASE_URL}/api/v2/users/${user_id}" >/dev/null 2>&1 || true
        fi
    done
}

# Same as api_request_v2 but authenticates with HTTP basic auth instead of
# the admin API key - used to exercise endpoints as a limited user.
api_request_v2_basic() {
    local method="$1"
    local endpoint="$2"
    local data="${3:-}"
    local expected_status="${4:-200}"
    local description="${5:-API v2 request}"
    local username="$6"
    local password="$7"

    increment_test
    print_test "$description"

    local curl_opts=(
        -s
        -w "\n%{http_code}"
        -u "${username}:${password}"
        -H "Content-Type: application/json"
        -H "Accept: application/json"
        --max-time 30
    )
    # curl -X HEAD waits for a body a HEAD response never sends; --head reads headers only.
    if [[ "$method" == "HEAD" ]]; then
        curl_opts+=(--head)
    else
        curl_opts+=(-X "$method")
    fi

    if [[ -n "$data" ]]; then
        curl_opts+=(-d "$data")
    fi

    local response
    local http_code
    local body

    response=$(curl "${curl_opts[@]}" "${API_BASE_URL}/api/v2${endpoint}")
    http_code=$(echo "$response" | tail -1)
    body=$(echo "$response" | sed '$d')

    LAST_RESPONSE_BODY="$body"
    LAST_RESPONSE_CODE="$http_code"

    if [[ "$http_code" -eq "$expected_status" ]]; then
        print_pass "$description (HTTP $http_code)"
        return 0
    else
        print_fail "$description - Expected $expected_status, got $http_code"
        echo "Response: $body"
        return 1
    fi
}

cleanup_existing_self_edit_test_data() {
    local user_id
    user_id=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/users" 2>/dev/null | jq -r '.data.users[]? | select(.username == "self_edit_test_user" or .username == "self_edit_hijacked") | .user_id' 2>/dev/null)
    if [[ -n "$user_id" ]]; then
        curl -s -X DELETE -H "X-API-Key: $API_KEY" \
            "${API_BASE_URL}/api/v2/users/$user_id" >/dev/null 2>&1 || true
    fi

    local templ_id
    templ_id=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/permission-templates" 2>/dev/null | jq -r '.data.templates[]? | select(.name == "self_edit_test_templ") | .id' 2>/dev/null)
    if [[ -n "$templ_id" ]]; then
        curl -s -X DELETE -H "X-API-Key: $API_KEY" \
            "${API_BASE_URL}/api/v2/permission-templates/$templ_id" >/dev/null 2>&1 || true
    fi
}

test_users_self_edit_guard() {
    print_section "Users API - self-edit auth-field guard (gh #1327)"

    cleanup_existing_self_edit_test_data

    # Template with only user_edit_own (perm item 56 in the seed data), so the
    # user may maintain their own contact fields but nothing auth-critical.
    if ! api_request_v2 "POST" "/permission-templates" \
        '{"name":"self_edit_test_templ","descr":"gh #1327 test","permissions":[56]}' \
        201 "Create self-edit permission template"; then
        print_fail "Failed to create self-edit template - skipping suite"
        return 1
    fi

    # The create response carries no id - look it up by name.
    api_request_v2 "GET" "/permission-templates" "" 200 "List templates to find self-edit template id"
    local templ_id
    templ_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.templates[]? | select(.name == "self_edit_test_templ") | .id')
    if [[ -z "$templ_id" || "$templ_id" == "null" ]]; then
        increment_test
        print_fail "Could not resolve self_edit_test_templ id - skipping suite"
        return 1
    fi

    local password="S3lfEdit#Pass1"
    local create_data
    create_data=$(jq -n --arg pw "$password" --argjson tpl "$templ_id" \
        '{username: "self_edit_test_user", password: $pw, fullname: "Self Edit", email: "self_edit@example.com", perm_templ: $tpl, active: true}')
    if ! api_request_v2 "POST" "/users" "$create_data" 201 "Create limited self-edit user"; then
        print_fail "Failed to create self-edit user - skipping suite"
        return 1
    fi
    local user_id
    user_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')

    # Auth-critical fields must be rejected on self-edit.
    api_request_v2_basic "PUT" "/users/${user_id}" '{"username":"self_edit_hijacked"}' \
        403 "Self-edit username change rejected" "self_edit_test_user" "$password"
    api_request_v2_basic "PUT" "/users/${user_id}" '{"use_ldap":true}' \
        403 "Self-edit use_ldap change rejected" "self_edit_test_user" "$password"
    api_request_v2_basic "PUT" "/users/${user_id}" '{"active":false}' \
        403 "Self-edit active change rejected" "self_edit_test_user" "$password"
    api_request_v2_basic "PUT" "/users/${user_id}" '{"use_ldap":null}' \
        403 "Self-edit use_ldap null bypass rejected" "self_edit_test_user" "$password"
    api_request_v2_basic "PUT" "/users/${user_id}" '{"active":"true"}' \
        403 "Self-edit active string-true bypass rejected (persists as 0)" "self_edit_test_user" "$password"

    # Contact fields stay self-service, and restating stored values must pass
    # so GET->PUT round-tripping clients keep working.
    api_request_v2_basic "PUT" "/users/${user_id}" \
        '{"fullname":"Self Edit Updated","email":"self_edit_new@example.com"}' \
        200 "Self-edit contact fields accepted" "self_edit_test_user" "$password"
    api_request_v2_basic "PUT" "/users/${user_id}" \
        '{"username":"self_edit_test_user","active":true,"description":"round trip"}' \
        200 "Self-edit with unchanged auth fields accepted" "self_edit_test_user" "$password"

    # Verify nothing auth-critical actually changed and contact edits landed.
    api_request_v2 "GET" "/users/${user_id}" "" 200 "Get self-edit user after attempts"
    assert_json "Username unchanged after self-edit attempts" "$LAST_RESPONSE_BODY" '.data.user.username' "self_edit_test_user"
    assert_json "Account still active after self-edit attempts" "$LAST_RESPONSE_BODY" '.data.user.active' "true"
    assert_json "Contact edit landed" "$LAST_RESPONSE_BODY" '.data.user.fullname' "Self Edit Updated"

    # An admin (API key) still changes these fields freely.
    api_request_v2 "PUT" "/users/${user_id}" '{"username":"self_edit_hijacked"}' \
        200 "Admin rename of the same user accepted"

    # Cleanup
    api_request_v2 "DELETE" "/users/${user_id}" "" 200 "Delete self-edit test user"
    api_request_v2 "DELETE" "/permission-templates/${templ_id}" "" 200 "Delete self-edit test template"
}

test_users_perm_templ_validation() {
    print_section "Users API - perm_templ validation (gh #1219)"

    cleanup_existing_perm_templ_test_users

    # Invalid perm_templ on create must 400, not silently store a broken user.
    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_zero","password":"P0werAdmin1","perm_templ":0}' \
        400 "Reject create with perm_templ=0"

    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_unknown","password":"P0werAdmin1","perm_templ":99999}' \
        400 "Reject create with unknown perm_templ id"

    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_str","password":"P0werAdmin1","perm_templ":"admin"}' \
        400 "Reject create with non-numeric perm_templ"

    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_malformed","password":"P0werAdmin1","perm_templ":"2foo"}' \
        400 "Reject create with malformed numeric perm_templ"

    # Group templates exist in the seed data starting at id 6; users must not use them.
    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_group","password":"P0werAdmin1","perm_templ":6}' \
        400 "Reject create with group-typed perm_templ"

    # Valid perm_templ still works.
    local valid_data='{"username":"perm_templ_valid_user","password":"P0werAdmin1","fullname":"Perm Templ Valid","email":"perm_templ_valid@example.com","perm_templ":1,"active":true}'
    if ! api_request_v2 "POST" "/users" "$valid_data" 201 "Create with valid perm_templ"; then
        print_fail "Failed to create user with valid perm_templ - skipping follow-ups"
        return 1
    fi
    local valid_id
    valid_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')

    # Listing must include the freshly created user (the JOIN fix surfaces broken rows too).
    api_request_v2 "GET" "/users" "" 200 "List users after create"
    if ! echo "$LAST_RESPONSE_BODY" | jq -e '.data.users[] | select(.username == "perm_templ_valid_user")' >/dev/null 2>&1; then
        increment_test
        print_fail "Created user not present in GET /users response"
    fi

    # Omitted perm_templ on create stays accepted (repo default keeps existing behavior).
    api_request_v2 "POST" "/users" \
        '{"username":"perm_templ_omitted_user","password":"P0werAdmin1","fullname":"Perm Templ Omitted","email":"perm_templ_omitted@example.com","active":true}' \
        201 "Allow create with perm_templ omitted (repo default)"
    local omitted_id
    omitted_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')

    # Update path must reject the same invalid values - including explicit null,
    # because the repo update path has no default fallback.
    api_request_v2 "PUT" "/users/${valid_id}" '{"perm_templ":0}' \
        400 "Reject update with perm_templ=0"
    api_request_v2 "PUT" "/users/${valid_id}" '{"perm_templ":99999}' \
        400 "Reject update with unknown perm_templ id"
    api_request_v2 "PUT" "/users/${valid_id}" '{"perm_templ":null}' \
        400 "Reject update with perm_templ=null"
    api_request_v2 "PUT" "/users/${valid_id}" '{"perm_templ":2}' \
        200 "Accept update with valid perm_templ"

    # Cleanup
    api_request_v2 "DELETE" "/users/${valid_id}" "" 200 "Delete perm_templ valid test user"
    if [[ -n "$omitted_id" && "$omitted_id" != "null" ]]; then
        api_request_v2 "DELETE" "/users/${omitted_id}" "" 200 "Delete perm_templ omitted test user"
    fi
}

##############################################################################
# Test: Limited-user permission gates (identity matrix)
##############################################################################

# Every other suite authenticates with the ueberuser key, which satisfies every
# gate. These identities are created through the API and authenticate with
# basic auth so the 403 branches in the v2 controllers actually run.
LUG_PASSWORD="LimitedUs3r#Pass1"
LUG_ZONE_ID=""          # owned by lug_client and lug_content
LUG_OTHER_ZONE_ID=""    # owned by the admin key only
LUG_GLOBAL_ZT_ID=""     # global zone template (owner 0)
LUG_ADMIN_ZT_ID=""      # personal zone template owned by the admin user
LUG_ADMIN_USER_ID=""
LUG_ADMIN_TEMPL_ID=""
LUG_GROUP_ID=""
# Per-identity user/template ids, assigned by lug_make_identity (bash 3 has no
# associative arrays).
LUG_UID_nobody="" LUG_UID_client="" LUG_UID_content="" LUG_UID_useredit=""
LUG_TID_nobody="" LUG_TID_client=""

# lug_as USER METHOD ENDPOINT DATA STATUS DESCRIPTION - a mismatch is counted
# but never aborts the run, so every gate in the matrix gets reported.
lug_as() {
    local user="$1"
    shift
    api_request_v2_basic "$1" "$2" "$3" "$4" "$5" "$user" "$LUG_PASSWORD" || true
}

# Admin-key variant with the same never-abort behaviour.
lug_admin() {
    api_request_v2 "$1" "$2" "$3" "$4" "$5" || true
}

lug_admin_get() {
    curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" "${API_BASE_URL}/api/v2$1"
}

lug_lookup_perm_templ() {
    lug_admin_get "/permission-templates" | jq -r --arg n "$1" '.data.templates[]? | select(.name == $n) | .id' | head -1
}

lug_lookup_user() {
    lug_admin_get "/users?username=$1" | jq -r '.data.users[0]?.user_id // empty'
}

# Removes anything a previous aborted run left behind. Zones first: a user who
# still owns zones cannot be deleted without a transfer target.
lug_cleanup() {
    local id
    for id in $(lug_admin_get "/zones" | jq -r '.data.zones[]? | select(.name | startswith("lug-")) | .id'); do
        curl -s -X DELETE -H "X-API-Key: $API_KEY" "${API_BASE_URL}/api/v2/zones/${id}" >/dev/null 2>&1 || true
    done
    for id in $(lug_admin_get "/zone-templates" | jq -r '.data.templates[]? | select(.name | startswith("lug_")) | .id'); do
        curl -s -X DELETE -H "X-API-Key: $API_KEY" "${API_BASE_URL}/api/v2/zone-templates/${id}" >/dev/null 2>&1 || true
    done
    for id in $(lug_admin_get "/users" | jq -r '.data.users[]? | select(.username | startswith("lug_")) | .user_id'); do
        curl -s -X DELETE -H "X-API-Key: $API_KEY" "${API_BASE_URL}/api/v2/users/${id}" >/dev/null 2>&1 || true
    done
    for id in $(lug_admin_get "/permission-templates" | jq -r '.data.templates[]? | select(.name | startswith("lug_")) | .id'); do
        curl -s -X DELETE -H "X-API-Key: $API_KEY" "${API_BASE_URL}/api/v2/permission-templates/${id}" >/dev/null 2>&1 || true
    done
}

# lug_make_identity NAME "perm ids as JSON array" - template + user, both prefixed lug_.
lug_make_identity() {
    local name="$1" perms="$2" templ_id user_id
    if ! api_request_v2 "POST" "/permission-templates" \
        "{\"name\":\"lug_${name}_templ\",\"descr\":\"limited-user gate matrix\",\"permissions\":${perms}}" \
        201 "Create template for lug_${name}"; then
        return 1
    fi
    templ_id=$(lug_lookup_perm_templ "lug_${name}_templ")
    if [[ -z "$templ_id" ]]; then
        increment_test
        print_fail "Could not resolve template id for lug_${name}"
        return 1
    fi
    eval "LUG_TID_${name}=\"$templ_id\""

    local body
    body=$(jq -n --arg u "lug_${name}" --arg pw "$LUG_PASSWORD" --argjson t "$templ_id" \
        '{username: $u, password: $pw, fullname: ("LUG " + $u), email: ($u + "@example.com"), perm_templ: $t, active: true}')
    if ! api_request_v2 "POST" "/users" "$body" 201 "Create user lug_${name}"; then
        return 1
    fi
    user_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id')
    eval "LUG_UID_${name}=\"$user_id\""
}

lug_setup() {
    lug_cleanup

    # Permission ids from the perm_items seed: 41 zone_master_add, 43 content_view_own,
    # 44 content_edit_own, 54 user_view_others, 55 user_add_new, 57 user_edit_others,
    # 59 user_edit_templ_perm, 60 templ_perm_add, 61 templ_perm_edit, 62 content_edit_own_as_client,
    # 63 zone_templ_add, 64 zone_templ_edit.
    lug_make_identity "nobody" "[]" || return 1
    lug_make_identity "client" "[43,62,63,64]" || return 1
    lug_make_identity "content" "[43,44]" || return 1
    lug_make_identity "useradd" "[54,55]" || return 1
    lug_make_identity "useredit" "[54,57]" || return 1
    lug_make_identity "templ" "[60,61]" || return 1
    lug_make_identity "usertempl" "[59]" || return 1

    LUG_ADMIN_USER_ID=$(lug_lookup_user "admin")
    if [[ -n "$LUG_ADMIN_USER_ID" ]]; then
        LUG_ADMIN_TEMPL_ID=$(lug_admin_get "/users/${LUG_ADMIN_USER_ID}" | jq -r '.data.user.perm_templ // empty')
    fi
    LUG_GROUP_ID=$(lug_admin_get "/groups" | jq -r '.data.groups[0]?.id // empty')

    if ! api_request_v2 "POST" "/zones" '{"name":"lug-owned.example.com","type":"MASTER"}' 201 "Create zone owned by limited users"; then
        return 1
    fi
    LUG_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    lug_admin "POST" "/zones/${LUG_ZONE_ID}/owners" "{\"user_id\":${LUG_UID_client}}" 201 "Make lug_client an owner"
    lug_admin "POST" "/zones/${LUG_ZONE_ID}/owners" "{\"user_id\":${LUG_UID_content}}" 201 "Make lug_content an owner"

    if ! api_request_v2 "POST" "/zones" '{"name":"lug-other.example.com","type":"MASTER"}' 201 "Create zone no limited user owns"; then
        return 1
    fi
    LUG_OTHER_ZONE_ID=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")

    if api_request_v2 "POST" "/zone-templates" '{"name":"lug_global_zt","description":"global","is_global":true}' 201 "Create global zone template"; then
        LUG_GLOBAL_ZT_ID=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id')
    fi
    if api_request_v2 "POST" "/zone-templates" '{"name":"lug_admin_zt","description":"admin-owned"}' 201 "Create admin-owned zone template"; then
        LUG_ADMIN_ZT_ID=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id')
    fi
}

lug_test_nobody() {
    print_section "Limited users - no permissions at all"
    local me="${LUG_UID_nobody}" other="${LUG_UID_content}" z="$LUG_ZONE_ID"

    lug_as lug_nobody "GET" "/users" "" 403 "nobody: list users rejected"
    lug_as lug_nobody "GET" "/users/${me}" "" 200 "nobody: may read own account"
    lug_as lug_nobody "GET" "/users/${other}" "" 403 "nobody: other account hidden"
    lug_as lug_nobody "POST" "/users" '{"username":"lug_by_nobody","password":"LimitedUs3r#Pass1"}' 403 "nobody: create user rejected"
    lug_as lug_nobody "PUT" "/users/${other}" '{"fullname":"x"}' 403 "nobody: edit other user rejected"
    lug_as lug_nobody "DELETE" "/users/${other}" "" 403 "nobody: delete other user rejected"
    lug_as lug_nobody "PATCH" "/users/${other}" '{"perm_templ":1}' 403 "nobody: retemplate other user rejected"

    lug_as lug_nobody "GET" "/groups" "" 200 "nobody: group list is own groups only"
    assert_json "nobody: sees no groups" "$LAST_RESPONSE_BODY" '.data.groups | length' "0"
    lug_as lug_nobody "POST" "/groups" '{"name":"lug_group","description":"x","perm_templ_id":6}' 403 "nobody: create group rejected"
    if [[ -n "$LUG_GROUP_ID" ]]; then
        local g="$LUG_GROUP_ID"
        lug_as lug_nobody "GET" "/groups/${g}" "" 403 "nobody: non-member cannot read group"
        lug_as lug_nobody "PUT" "/groups/${g}" '{"name":"lug_renamed"}' 403 "nobody: update group rejected"
        lug_as lug_nobody "DELETE" "/groups/${g}" "" 403 "nobody: delete group rejected"
        lug_as lug_nobody "GET" "/groups/${g}/members" "" 403 "nobody: list members rejected"
        lug_as lug_nobody "POST" "/groups/${g}/members" "{\"user_id\":${me}}" 403 "nobody: add member rejected"
        lug_as lug_nobody "DELETE" "/groups/${g}/members/${me}" "" 403 "nobody: remove member rejected"
        lug_as lug_nobody "GET" "/groups/${g}/zones" "" 403 "nobody: list group zones rejected"
        lug_as lug_nobody "POST" "/groups/${g}/zones" "{\"zone_id\":${z}}" 403 "nobody: assign zone to group rejected"
        lug_as lug_nobody "DELETE" "/groups/${g}/zones/${z}" "" 403 "nobody: unassign zone from group rejected"
    fi

    lug_as lug_nobody "GET" "/permissions" "" 403 "nobody: list permissions rejected"
    lug_as lug_nobody "GET" "/permissions/53" "" 403 "nobody: read permission rejected"
    lug_as lug_nobody "GET" "/permission-templates" "" 403 "nobody: list permission templates rejected"
    lug_as lug_nobody "GET" "/permission-templates/${LUG_TID_nobody}" "" 403 "nobody: read permission template rejected"
    lug_as lug_nobody "POST" "/permission-templates" '{"name":"lug_x","descr":"x"}' 403 "nobody: create permission template rejected"
    lug_as lug_nobody "PUT" "/permission-templates/${LUG_TID_nobody}" '{"name":"lug_x","descr":"x"}' 403 "nobody: update permission template rejected"
    lug_as lug_nobody "DELETE" "/permission-templates/${LUG_TID_nobody}" "" 403 "nobody: delete permission template rejected"

    lug_as lug_nobody "POST" "/zones" '{"name":"lug-nobody.example.com","type":"MASTER"}' 403 "nobody: create zone rejected"
    lug_as lug_nobody "GET" "/zones" "" 200 "nobody: zone list is filtered"
    assert_json "nobody: sees no zones" "$LAST_RESPONSE_BODY" '.data.zones | length' "0"
    lug_as lug_nobody "GET" "/zones/${z}" "" 404 "nobody: read zone rejected"
    lug_as lug_nobody "PUT" "/zones/${z}" '{"type":"NATIVE"}' 404 "nobody: update zone rejected"
    lug_as lug_nobody "DELETE" "/zones/${z}" "" 404 "nobody: delete zone rejected"
    lug_as lug_nobody "GET" "/zones/${z}/records" "" 404 "nobody: list records rejected"
    lug_as lug_nobody "POST" "/zones/${z}/records" '{"name":"x","type":"A","content":"192.0.2.9"}' 404 "nobody: create record rejected"
    lug_as lug_nobody "GET" "/zones/${z}/rrsets" "" 404 "nobody: list rrsets rejected"
    lug_as lug_nobody "PUT" "/zones/${z}/rrsets" '{"name":"x","type":"A","records":[{"content":"192.0.2.9"}]}' 404 "nobody: replace rrset rejected"
    lug_as lug_nobody "DELETE" "/zones/${z}/rrsets/x/A" "" 404 "nobody: delete rrset rejected"
    lug_as lug_nobody "POST" "/zones/${z}/records/bulk" '{"operations":[{"action":"create","name":"x","type":"A","content":"192.0.2.9"}]}' 404 "nobody: bulk records rejected"
    lug_as lug_nobody "GET" "/zones/${z}/owners" "" 404 "nobody: list owners rejected"
    lug_as lug_nobody "POST" "/zones/${z}/owners" "{\"user_id\":${me}}" 404 "nobody: add owner rejected"
    lug_as lug_nobody "DELETE" "/zones/${z}/owners/${other}" "" 404 "nobody: remove owner rejected"
    lug_as lug_nobody "GET" "/zones/${z}/metadata" "" 404 "nobody: list metadata rejected"
    lug_as lug_nobody "GET" "/zones/${z}/metadata/ALLOW-AXFR-FROM" "" 404 "nobody: read metadata kind rejected"
    lug_as lug_nobody "PUT" "/zones/${z}/metadata/ALLOW-AXFR-FROM" '{"values":["192.0.2.0/24"]}' 404 "nobody: set metadata rejected"
    lug_as lug_nobody "DELETE" "/zones/${z}/metadata/ALLOW-AXFR-FROM" "" 404 "nobody: delete metadata rejected"
    lug_as lug_nobody "GET" "/zones/${z}/dnssec" "" 404 "nobody: dnssec status rejected"
    lug_as lug_nobody "POST" "/zones/${z}/dnssec" '{"enabled":true}' 404 "nobody: dnssec enable rejected"

    lug_as lug_nobody "GET" "/zone-templates" "" 403 "nobody: list zone templates rejected"
    lug_as lug_nobody "POST" "/zone-templates" '{"name":"lug_nobody_zt","description":"x"}' 403 "nobody: create zone template rejected"
    if [[ -n "$LUG_GLOBAL_ZT_ID" ]]; then
        lug_as lug_nobody "GET" "/zone-templates/${LUG_GLOBAL_ZT_ID}" "" 403 "nobody: read zone template rejected"
        lug_as lug_nobody "GET" "/zone-templates/${LUG_GLOBAL_ZT_ID}/records" "" 403 "nobody: list template records rejected"
    fi

    lug_as lug_nobody "POST" "/dynamic-dns" '{"hostname":"www.lug-owned.example.com","ipv4":"192.0.2.9"}' 403 "nobody: dynamic DNS rejected"
}

lug_test_client() {
    print_section "Limited users - client-level record editor (own_as_client)"
    local z="$LUG_ZONE_ID" oz="$LUG_OTHER_ZONE_ID" a_id soa_id

    lug_as lug_client "GET" "/zones/${z}" "" 200 "client: may read owned zone"
    lug_as lug_client "GET" "/zones/${oz}" "" 404 "client: zone owned by someone else hidden"
    lug_as lug_client "GET" "/zones" "" 200 "client: zone list filtered to owned zones"
    assert_json "client: list excludes the other zone" "$LAST_RESPONSE_BODY" "[.data.zones[] | select(.id == ${oz})] | length" "0"

    # Record-type gate: A passes, SOA/NS are refused on create, retype, edit and delete.
    lug_as lug_client "POST" "/zones/${z}/records" '{"name":"www","type":"A","content":"192.0.2.10"}' 201 "client: may create an A record"
    a_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.record_id // .data.id // empty')
    lug_as lug_client "POST" "/zones/${z}/records" '{"name":"sub","type":"NS","content":"ns1.example.com"}' 403 "client: NS create rejected"
    lug_as lug_client "POST" "/zones/${z}/records" '{"name":"sub","type":"LUA","content":"A \"192.0.2.1\""}' 403 "client: LUA create rejected"
    if [[ -n "$a_id" ]]; then
        lug_as lug_client "PUT" "/zones/${z}/records/${a_id}" '{"name":"sub","type":"NS","content":"ns1.example.com"}' 403 "client: retyping A to NS rejected"
        lug_as lug_client "PUT" "/zones/${z}/records/${a_id}" '{"content":"192.0.2.11"}' 200 "client: may edit own A record"
    fi
    soa_id=$(lug_admin_get "/zones/${z}/records?type=SOA" | jq -r '.data.records[] | select(.type == "SOA") | .id' | head -1)
    if [[ -n "$soa_id" ]]; then
        lug_as lug_client "PUT" "/zones/${z}/records/${soa_id}" '{"ttl":300}' 403 "client: SOA edit rejected"
        lug_as lug_client "PUT" "/zones/${z}/records/${soa_id}" '{"type":"A","content":"192.0.2.1"}' 403 "client: relabelling SOA as A rejected"
        lug_as lug_client "DELETE" "/zones/${z}/records/${soa_id}" "" 403 "client: SOA delete rejected"
    fi
    lug_as lug_client "POST" "/zones/${oz}/records" '{"name":"www","type":"A","content":"192.0.2.10"}' 404 "client: record write on unowned zone rejected"

    lug_as lug_client "PUT" "/zones/${z}/rrsets" '{"name":"rr","type":"A","records":[{"content":"192.0.2.20"}]}' 200 "client: may replace an A rrset"
    lug_as lug_client "PUT" "/zones/${z}/rrsets" '{"name":"rr","type":"NS","records":[{"content":"ns1.example.com"}]}' 403 "client: NS rrset replace rejected"
    lug_as lug_client "DELETE" "/zones/${z}/rrsets/rr/NS" "" 403 "client: NS rrset delete rejected"
    lug_as lug_client "POST" "/zones/${z}/records/bulk" '{"operations":[{"action":"create","name":"bulk","type":"NS","content":"ns1.example.com"}]}' 403 "client: bulk NS create rejected"
    lug_as lug_client "POST" "/zones/${z}/records/bulk" '{"operations":[{"action":"create","name":"bulk","type":"A","content":"192.0.2.30"}]}' 200 "client: bulk A create allowed"

    # Content rights are not meta/ownership/dnssec/delete rights.
    lug_as lug_client "PUT" "/zones/${z}" '{"type":"NATIVE"}' 403 "client: zone settings change rejected"
    lug_as lug_client "DELETE" "/zones/${z}" "" 403 "client: zone delete rejected"
    lug_as lug_client "GET" "/zones/${z}/owners" "" 403 "client: owners hidden without ownership_view"
    lug_as lug_client "POST" "/zones/${z}/owners" "{\"user_id\":${LUG_UID_nobody}}" 403 "client: add owner rejected"
    lug_as lug_client "DELETE" "/zones/${z}/owners/${LUG_UID_content}" "" 403 "client: remove owner rejected"
    lug_as lug_client "GET" "/zones/${z}/metadata" "" 403 "client: metadata hidden without metadata_view"
    lug_as lug_client "PUT" "/zones/${z}/metadata/ALLOW-AXFR-FROM" '{"values":["192.0.2.0/24"]}' 403 "client: set metadata rejected"
    lug_as lug_client "POST" "/zones/${z}/dnssec" '{"enabled":true}' 403 "client: dnssec enable rejected"

    # Dynamic DNS: a client-level owner may update, and only within owned zones.
    lug_as lug_client "POST" "/dynamic-dns" '{"hostname":"www.lug-owned.example.com","ipv4":"192.0.2.12"}' 200 "client: dynamic DNS update on owned zone"
    assert_json "client: dynamic DNS reports the change" "$LAST_RESPONSE_BODY" '.data.changed' "true"
    lug_as lug_client "POST" "/dynamic-dns" '{"hostname":"www.lug-other.example.com","ipv4":"192.0.2.12"}' 404 "client: dynamic DNS on unowned zone is nohost"
    lug_as lug_client "POST" "/dynamic-dns" '{"hostname":"www.lug-owned.example.com"}' 400 "client: dynamic DNS without an address rejected"

    # Zone templates: personal only, and the record-type gate applies to template records.
    local zt_id rec_id ns_id
    lug_as lug_client "POST" "/zone-templates" '{"name":"lug_client_zt","description":"x","is_global":true}' 403 "client: global zone template create rejected"
    lug_as lug_client "POST" "/zone-templates" '{"name":"lug_client_zt","description":"x"}' 201 "client: may create a personal zone template"
    zt_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id // empty')
    if [[ -n "$zt_id" ]]; then
        lug_as lug_client "PUT" "/zone-templates/${zt_id}" '{"name":"lug_client_zt","description":"y","is_global":true}' 403 "client: promoting own template to global rejected"
        lug_as lug_client "PUT" "/zone-templates/${zt_id}" '{"name":"lug_client_zt","description":"y"}' 200 "client: may edit own template"
        lug_as lug_client "POST" "/zone-templates/${zt_id}/records" '{"name":"www","type":"A","content":"192.0.2.40"}' 201 "client: may add an A template record"
        rec_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id // empty')
        lug_as lug_client "POST" "/zone-templates/${zt_id}/records" '{"name":"[ZONE]","type":"NS","content":"ns1.example.com"}' 403 "client: NS template record rejected"
        lug_as lug_client "POST" "/zone-templates/${zt_id}/records" '{"name":"[ZONE]","type":"SOA","content":"ns1.example.com hostmaster.example.com 0 28800 7200 604800 86400"}' 403 "client: SOA template record rejected"
        lug_as lug_client "POST" "/zone-templates/${zt_id}/records" '{"name":"lua","type":"LUA","content":"A \"192.0.2.1\""}' 403 "client: LUA template record rejected"
        if [[ -n "$rec_id" ]]; then
            lug_as lug_client "PUT" "/zone-templates/${zt_id}/records/${rec_id}" '{"name":"www","type":"NS","content":"ns1.example.com"}' 403 "client: retyping template A to NS rejected"
        fi
        # An admin-authored NS record in the client's template stays out of reach.
        if lug_admin "POST" "/zone-templates/${zt_id}/records" '{"name":"[ZONE]","type":"NS","content":"ns1.example.com"}' 201 "admin: seed NS record into client template"; then
            ns_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.id // empty')
            if [[ -n "$ns_id" ]]; then
                lug_as lug_client "PUT" "/zone-templates/${zt_id}/records/${ns_id}" '{"name":"www","type":"A","content":"192.0.2.41"}' 403 "client: relabelling template NS as A rejected"
                lug_as lug_client "DELETE" "/zone-templates/${zt_id}/records/${ns_id}" "" 403 "client: template NS delete rejected"
            fi
        fi
    fi
    if [[ -n "$LUG_GLOBAL_ZT_ID" ]]; then
        lug_as lug_client "PUT" "/zone-templates/${LUG_GLOBAL_ZT_ID}" '{"name":"lug_global_zt","description":"y"}' 403 "client: editing a global template rejected"
        lug_as lug_client "DELETE" "/zone-templates/${LUG_GLOBAL_ZT_ID}" "" 403 "client: deleting a global template rejected"
        lug_as lug_client "POST" "/zone-templates/${LUG_GLOBAL_ZT_ID}/records" '{"name":"www","type":"A","content":"192.0.2.40"}' 403 "client: adding to a global template rejected"
    fi
    if [[ -n "$LUG_ADMIN_ZT_ID" ]]; then
        lug_as lug_client "GET" "/zone-templates/${LUG_ADMIN_ZT_ID}" "" 403 "client: another user's template hidden"
        lug_as lug_client "PUT" "/zone-templates/${LUG_ADMIN_ZT_ID}" '{"name":"lug_admin_zt","description":"y"}' 403 "client: editing another user's template rejected"
        lug_as lug_client "DELETE" "/zone-templates/${LUG_ADMIN_ZT_ID}" "" 403 "client: deleting another user's template rejected"
    fi
}

lug_test_content() {
    print_section "Limited users - content editor without meta rights"
    local z="$LUG_ZONE_ID"

    # Positive control for the record-type gate: content_edit_own may write NS.
    lug_as lug_content "POST" "/zones/${z}/records" '{"name":"sub2","type":"NS","content":"ns1.example.com"}' 201 "content: NS create allowed at own level"
    lug_as lug_content "PUT" "/zones/${z}" '{"description":"content editors may describe"}' 200 "content: description update allowed"
    lug_as lug_content "PUT" "/zones/${z}" '{"type":"NATIVE"}' 403 "content: zone type change needs meta rights"
    lug_as lug_content "POST" "/zones/${z}/owners" "{\"user_id\":${LUG_UID_nobody}}" 403 "content: add owner needs meta rights"
    lug_as lug_content "DELETE" "/zones/${z}/owners/${LUG_UID_client}" "" 403 "content: remove owner needs meta rights"
    lug_as lug_content "PUT" "/zones/${z}/metadata/ALLOW-AXFR-FROM" '{"values":["192.0.2.0/24"]}' 403 "content: set metadata needs meta rights"
    lug_as lug_content "DELETE" "/zones/${z}" "" 403 "content: zone delete needs delete rights"
    lug_as lug_content "POST" "/zones" '{"name":"lug-content.example.com","type":"MASTER"}' 403 "content: zone create needs zone_master_add"
    lug_as lug_content "POST" "/zones/${z}/dnssec" '{"enabled":true}' 403 "content: dnssec needs dnssec_manage_own"
}

lug_test_useradd() {
    print_section "Limited users - user_add_new without ueberuser"
    local other="${LUG_UID_content}" created

    if [[ -n "$LUG_ADMIN_TEMPL_ID" ]]; then
        lug_as lug_useradd "POST" "/users" \
            "{\"username\":\"lug_escalated\",\"password\":\"${LUG_PASSWORD}\",\"perm_templ\":${LUG_ADMIN_TEMPL_ID}}" \
            403 "useradd: creating a superuser rejected"
        assert_json "useradd: no superuser row was created" "$(lug_admin_get '/users?username=lug_escalated')" '.data.users | length' "0"
    fi
    if [[ -n "$LUG_GROUP_ID" ]]; then
        lug_as lug_useradd "POST" "/users" \
            "{\"username\":\"lug_grouped\",\"password\":\"${LUG_PASSWORD}\",\"groups\":[${LUG_GROUP_ID}]}" \
            403 "useradd: assigning groups needs ueberuser"
        assert_json "useradd: no grouped row was created" "$(lug_admin_get '/users?username=lug_grouped')" '.data.users | length' "0"
    fi

    # Omitted perm_templ must land on the minimal template, never Administrator.
    lug_as lug_useradd "POST" "/users" "{\"username\":\"lug_defaulted\",\"password\":\"${LUG_PASSWORD}\"}" 201 "useradd: may create a user without perm_templ"
    created=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user_id // empty')
    if [[ -n "$created" ]]; then
        lug_admin "GET" "/users/${created}" "" 200 "admin: read defaulted user"
        assert_json "useradd: defaulted user is not an admin" "$LAST_RESPONSE_BODY" '.data.user.is_admin' "false"
        if [[ -n "$LUG_ADMIN_TEMPL_ID" ]]; then
            increment_test
            if [[ "$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.user.perm_templ')" != "$LUG_ADMIN_TEMPL_ID" ]]; then
                print_pass "useradd: defaulted user is not on the superuser template"
            else
                print_fail "useradd: defaulted user landed on the superuser template"
            fi
        fi
    fi

    lug_as lug_useradd "PUT" "/users/${other}" '{"fullname":"x"}' 403 "useradd: editing users needs user_edit_others"
    lug_as lug_useradd "DELETE" "/users/${other}" "" 403 "useradd: deleting users needs user_edit_others"
    lug_as lug_useradd "PATCH" "/users/${other}" "{\"perm_templ\":${LUG_TID_nobody}}" 403 "useradd: retemplating users rejected"
}

lug_test_useredit() {
    print_section "Limited users - user_edit_others without password/template rights"
    local me="${LUG_UID_useredit}" target="${LUG_UID_nobody}"

    lug_as lug_useredit "PUT" "/users/${target}" '{"fullname":"Renamed by delegate"}' 200 "useredit: may edit another user's details"
    lug_as lug_useredit "PUT" "/users/${target}" "{\"password\":\"${LUG_PASSWORD}\"}" 403 "useredit: password change needs user_passwd_edit_others"
    if [[ -n "$LUG_ADMIN_TEMPL_ID" ]]; then
        lug_as lug_useredit "PUT" "/users/${target}" "{\"perm_templ\":${LUG_ADMIN_TEMPL_ID}}" 403 "useredit: promoting a user to superuser rejected"
        lug_as lug_useredit "PUT" "/users/${me}" "{\"perm_templ\":${LUG_ADMIN_TEMPL_ID}}" 403 "useredit: self-promotion rejected"
    fi
    lug_as lug_useredit "PUT" "/users/${target}" "{\"perm_templ\":${LUG_TID_client}}" 403 "useredit: retemplating needs user_edit_templ_perm"
    lug_as lug_useredit "PUT" "/users/${target}" "{\"perm_templ\":${LUG_TID_nobody},\"fullname\":\"Round trip\"}" 200 "useredit: restating the current template is not a change"
    lug_as lug_useredit "PATCH" "/users/${target}" "{\"perm_templ\":${LUG_TID_client}}" 403 "useredit: PATCH retemplate needs user_edit_templ_perm"
    lug_admin "GET" "/users/${target}" "" 200 "admin: read target after delegate edits"
    assert_json "useredit: target template unchanged" "$LAST_RESPONSE_BODY" '.data.user.perm_templ' "${LUG_TID_nobody}"

    if [[ -n "$LUG_ADMIN_USER_ID" ]]; then
        lug_as lug_useredit "PUT" "/users/${LUG_ADMIN_USER_ID}" '{"fullname":"x"}' 403 "useredit: delegate cannot edit a superuser"
        lug_as lug_useredit "DELETE" "/users/${LUG_ADMIN_USER_ID}" "" 403 "useredit: delegate cannot delete a superuser"
    fi
    lug_as lug_useredit "DELETE" "/users/${me}" "" 403 "useredit: self-delete rejected"
}

lug_test_templ() {
    print_section "Limited users - permission template editor without ueberuser"
    local created

    lug_as lug_templ "GET" "/permissions" "" 200 "templ: may list permissions"
    lug_as lug_templ "GET" "/permission-templates" "" 200 "templ: may list permission templates"
    lug_as lug_templ "POST" "/permission-templates" '{"name":"lug_escalate_templ","descr":"x","permissions":[53]}' 403 "templ: template granting ueberuser rejected"
    assert_json "templ: no escalation template was created" "$(lug_admin_get '/permission-templates')" '[.data.templates[] | select(.name == "lug_escalate_templ")] | length' "0"
    lug_as lug_templ "POST" "/permission-templates" '{"name":"lug_created_templ","descr":"x","permissions":[56]}' 201 "templ: may create an ordinary template"
    local created_body="$LAST_RESPONSE_BODY"
    created=$(lug_lookup_perm_templ "lug_created_templ")
    assert_json "templ: create returns the new template id" "$created_body" '.data.id | tostring' "$created"
    if [[ -n "$created" ]]; then
        lug_as lug_templ "PUT" "/permission-templates/${created}" '{"name":"lug_created_templ","descr":"x","permissions":[56,53]}' 403 "templ: adding ueberuser to own template rejected"
        lug_as lug_templ "PUT" "/permission-templates/${created}" '{"name":"lug_created_templ","descr":"y","permissions":[56,43]}' 200 "templ: may edit an ordinary template"
        lug_as lug_usertempl "DELETE" "/permission-templates/${created}" "" 403 "templ: delete rejected with only user_edit_templ_perm"
        lug_as lug_templ "DELETE" "/permission-templates/${created}" "" 200 "templ: delete allowed with templ_perm_edit"
    fi
    if [[ -n "$LUG_ADMIN_TEMPL_ID" ]]; then
        lug_as lug_templ "PUT" "/permission-templates/${LUG_ADMIN_TEMPL_ID}" '{"name":"lug_admin_renamed","descr":"x"}' 403 "templ: editing the superuser template rejected"
    fi
}

test_limited_user_gates() {
    print_section "Limited-user permission gates"

    if ! lug_setup; then
        print_fail "Limited-user setup failed - skipping matrix"
        lug_cleanup
        return 0
    fi

    lug_test_nobody
    lug_test_client
    lug_test_content
    lug_test_useradd
    lug_test_useredit
    lug_test_templ

    lug_cleanup
}

##############################################################################
# Test: Granular API Key Permissions (gh #795)
##############################################################################

# Run a one-shot SQL statement against the configured database. Best-effort:
# returns non-zero (and prints nothing) when the client/credentials are missing.
db_exec() {
    local sql="$1"
    case "${DB_TYPE:-mysql}" in
        mysql|mariadb)
            command -v mysql >/dev/null 2>&1 || return 1
            mysql --batch --skip-column-names -h"${DB_HOST:-localhost}" -u"${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" -e "$sql"
            ;;
        pgsql|postgres|postgresql)
            command -v psql >/dev/null 2>&1 || return 1
            PGPASSWORD="${DB_PASS}" psql -h"${DB_HOST:-localhost}" -U"${DB_USER}" -d"${DB_NAME}" -tA -c "$sql"
            ;;
        sqlite|sqlite3)
            command -v sqlite3 >/dev/null 2>&1 || return 1
            sqlite3 "${DB_NAME}" "$sql"
            ;;
        *)
            return 1
            ;;
    esac
}

# Stored form of an API key secret (mirrors DbApiKeyRepository::hashSecretKey).
hash_api_key() {
    printf 'sha256$%s' "$(printf '%s' "$1" | sha256sum | awk '{print $1}')"
}

# Like api_request_v2 but sends an explicit X-API-Key (first argument).
api_request_v2_with_key() {
    local key="$1"
    local method="$2"
    local endpoint="$3"
    local data="${4:-}"
    local expected_status="${5:-200}"
    local description="${6:-API v2 request}"

    increment_test
    print_test "$description"

    local curl_opts=(
        -s
        -w "\n%{http_code}"
        -H "X-API-Key: $key"
        -H "Content-Type: application/json"
        -H "Accept: application/json"
        --max-time 30
    )
    # curl -X HEAD waits for a body a HEAD response never sends; --head reads headers only.
    if [[ "$method" == "HEAD" ]]; then
        curl_opts+=(--head)
    else
        curl_opts+=(-X "$method")
    fi
    if [[ -n "$data" ]]; then
        curl_opts+=(-d "$data")
    fi

    local response http_code body
    response=$(curl "${curl_opts[@]}" "${API_BASE_URL}/api/v2${endpoint}")
    http_code=$(echo "$response" | tail -1)
    body=$(echo "$response" | sed '$d')
    LAST_RESPONSE_BODY="$body"
    LAST_RESPONSE_CODE="$http_code"

    if [[ "$method" == "POST" && "$endpoint" == "/zones" && "$http_code" == "201" ]]; then
        track_created_zone "$(echo "$data" | jq -r '.name // empty' 2>/dev/null)" "$body"
    fi

    if [[ "$http_code" -eq "$expected_status" ]]; then
        print_pass "$description (HTTP $http_code)"
        return 0
    else
        print_fail "$description - Expected $expected_status, got $http_code"
        echo "Response: $body"
        return 1
    fi
}

test_api_key_scopes() {
    print_section "Granular API Key Permissions (gh #795)"

    # These tests seed scoped keys directly in the database; skip cleanly when
    # the DB client or credentials are not available to this runner.
    local owner_id
    if ! owner_id=$(db_exec "SELECT id FROM users WHERE username='admin' LIMIT 1;" 2>/dev/null); then
        skip "API key scope tests: database client or credentials not available to this runner"
        return 0
    fi
    if [[ -z "$owner_id" ]]; then
        print_fail "Seeded user 'admin' not found - API key scope tests cannot run"
        return 1
    fi
    owner_id=$(echo "$owner_id" | tr -d '[:space:]')

    local ro_secret="scopetest-readonly-key-aaaaaaaaaaaa"
    local ops_secret="scopetest-ops-key-bbbbbbbbbbbb"
    local zone_secret="scopetest-zone-key-cccccccccccc"
    local cu_secret="scopetest-cu-key-dddddddddddd"

    # Clean any leftovers from a previous run, then seed fresh keys.
    db_exec "DELETE FROM api_keys WHERE name IN ('scopetest-ro','scopetest-ops','scopetest-zone','scopetest-cu','scopetest-acme','scopetest-records');" >/dev/null 2>&1 || true

    db_exec "INSERT INTO api_keys (name, secret_key, created_by, is_readonly) VALUES ('scopetest-ro', '$(hash_api_key "$ro_secret")', ${owner_id}, TRUE);" >/dev/null 2>&1
    db_exec "INSERT INTO api_keys (name, secret_key, created_by, allowed_operations) VALUES ('scopetest-ops', '$(hash_api_key "$ops_secret")', ${owner_id}, 'view,create');" >/dev/null 2>&1
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('scopetest-zone', '$(hash_api_key "$zone_secret")', ${owner_id});" >/dev/null 2>&1
    db_exec "INSERT INTO api_keys (name, secret_key, created_by, allowed_operations) VALUES ('scopetest-cu', '$(hash_api_key "$cu_secret")', ${owner_id}, 'view,create,update');" >/dev/null 2>&1

    # Two zones: one in the zone-scoped key's allowlist, one outside it.
    local zone_a zone_b
    api_request_v2 "POST" "/zones" '{"name":"scope-allowed.apiscopetest.com","type":"MASTER"}' 201 "Create in-scope zone" || true
    zone_a=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    api_request_v2 "POST" "/zones" '{"name":"scope-denied.apiscopetest.com","type":"MASTER"}' 201 "Create out-of-scope zone" || true
    zone_b=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")

    local zone_key_id
    zone_key_id=$(db_exec "SELECT id FROM api_keys WHERE name='scopetest-zone' LIMIT 1;" 2>/dev/null | tr -d '[:space:]')
    if [[ -n "$zone_key_id" && -n "$zone_a" ]]; then
        db_exec "INSERT INTO api_key_zones (api_key_id, zone_id) VALUES (${zone_key_id}, ${zone_a});" >/dev/null 2>&1
    fi

    local acme_secret="scopetest-acme-key-eeeeeeeeeeee"
    db_exec "INSERT INTO api_keys (name, secret_key, created_by, acme_only) VALUES ('scopetest-acme', '$(hash_api_key "$acme_secret")', $owner_id, 1);" >/dev/null 2>&1
    api_request_v2_with_key "$acme_secret" "POST" "/zones/$zone_a/records" \
        '{"name":"_acme-challenge","type":"TXT","content":"challenge","ttl":60}' 201 "ACME key may add a challenge"
    api_request_v2_with_key "$acme_secret" "POST" "/zones/$zone_a/records/bulk" \
        '{"operations":[{"action":"create","name":"_acme-challenge.www","type":"TXT","content":"ok"},{"action":"create","name":"www","type":"TXT","content":"no"}]}' 403 "Reject mixed batch before writes"
    api_request_v2_with_key "$acme_secret" "GET" "/zones/$zone_a/rrsets/_acme-challenge.www/TXT" "" 404 "Rejected batch left no records"
    api_request_v2_with_key "$acme_secret" "DELETE" "/zones/$zone_a" "" 403 "Record key cannot delete the zone"
    api_request_v2_with_key "$acme_secret" "DELETE" "/zones/$zone_a/rrsets/_acme-challenge/TXT" "" 204 "ACME key may remove a challenge"

    local records_secret="scopetest-records-key-ffffffffffff"
    db_exec "INSERT INTO api_keys (name, secret_key, created_by, record_names, record_types) VALUES ('scopetest-records', '$(hash_api_key "$records_secret")', $owner_id, 'www.scope-allowed.apiscopetest.com', 'A');" >/dev/null 2>&1
    if api_request_v2_with_key "$records_secret" "GET" "/zones?per_page=1" "" 200 "Scoped key discovers only matching zones"; then
        local scoped_total
        scoped_total=$(echo "$LAST_RESPONSE_BODY" | jq -r '.pagination.total')
        if [[ "$scoped_total" == "1" ]]; then
            increment_test; print_pass "Pagination excludes unrelated zones"
        else
            increment_test; print_fail "Expected exactly one matching zone, got $scoped_total"
        fi
    fi
    api_request_v2_with_key "$records_secret" "GET" "/zones/$zone_b" "" 404 "Unrelated zone is not exposed"
    api_request_v2_with_key "$records_secret" "POST" "/zones/$zone_a/records" '{"name":"www","type":"A","content":"192.0.2.42","ttl":60}' 201 "Scoped key may add an A record"
    api_request_v2_with_key "$records_secret" "POST" "/zones/$zone_a/records" '{"name":"www","type":"TXT","content":"forbidden","ttl":60}' 403 "Scoped key may not add a TXT record"
    api_request_v2_with_key "$records_secret" "POST" "/zones/$zone_a/records/bulk" '{"operations":[{"action":"create","name":"www","type":"TXT","content":"forbidden","ttl":60}]}' 403 "Scoped key may not bulk-create a TXT record"
    if api_request_v2 "POST" "/zones/$zone_a/records" '{"name":"www","type":"TXT","content":"hidden","ttl":60}' 201 "Admin creates a TXT record outside scope"; then
        local hidden_id
        hidden_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.record.id // .data.record_id // empty')
        if [[ -n "$hidden_id" ]]; then
            api_request_v2_with_key "$records_secret" "GET" "/zones/$zone_a/records/$hidden_id" "" 404 "Out-of-scope record IDs are not exposed"
            api_request_v2_with_key "$records_secret" "PUT" "/zones/$zone_a/records/$hidden_id" '{"type":"A","content":"192.0.2.43"}' 404 "Out-of-scope record IDs cannot be updated"
            api_request_v2_with_key "$records_secret" "DELETE" "/zones/$zone_a/records/$hidden_id" "" 404 "Out-of-scope record IDs cannot be deleted"
        else
            increment_test; print_fail "No record id returned for the out-of-scope TXT record"
        fi
    fi
    api_request_v2_with_key "$records_secret" "GET" "/zones/$zone_a/rrsets/www/TXT" "" 404 "Out-of-scope RRsets are not exposed"
    api_request_v2_with_key "$acme_secret" "GET" "/zones/$zone_b" "" 200 "ACME-only keys without a name allowlist can discover zones"

    # Read-only key: view allowed, every write rejected with 403.
    api_request_v2_with_key "$ro_secret" "GET" "/zones/${zone_a}" "" 200 "Read-only key may GET a zone"
    api_request_v2_with_key "$ro_secret" "HEAD" "/zones/${zone_a}" "" 200 "Read-only key may HEAD a zone (routed to GET, not 405)"
    api_request_v2_with_key "$ro_secret" "POST" "/zones" '{"name":"ro-denied.example.com","type":"MASTER"}' 403 "Read-only key may not POST"
    api_request_v2_with_key "$ro_secret" "PUT" "/zones/${zone_a}" '{"type":"NATIVE"}' 403 "Read-only key may not PUT"
    api_request_v2_with_key "$ro_secret" "DELETE" "/zones/${zone_b}" "" 403 "Read-only key may not DELETE"

    # Operation-subset key (view+create): create allowed, update/delete rejected.
    api_request_v2_with_key "$ops_secret" "GET" "/zones/${zone_a}" "" 200 "Ops key may GET (view in subset)"
    api_request_v2_with_key "$ops_secret" "PUT" "/zones/${zone_a}" '{"type":"NATIVE"}' 403 "Ops key may not PUT (update not in subset)"
    api_request_v2_with_key "$ops_secret" "DELETE" "/zones/${zone_a}" "" 403 "Ops key may not DELETE (delete not in subset)"
    if api_request_v2_with_key "$ops_secret" "POST" "/zones" '{"name":"ops-allowed.example.com","type":"MASTER"}' 201 "Ops key may POST (create in subset)"; then
        local ops_created
        ops_created=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
        [[ -n "$ops_created" ]] && api_request_v2 "DELETE" "/zones/${ops_created}" "" 204 "Cleanup ops-created zone" || true
    fi

    # Operation scope is enforced per bulk action, not by the POST method: a
    # view+create key may not smuggle an update through the bulk endpoint.
    api_request_v2_with_key "$ops_secret" "POST" "/zones/${zone_a}/records/bulk" \
        '{"operations":[{"action":"update","id":1,"name":"x.scope-allowed.apiscopetest.com","type":"A","content":"192.0.2.9","ttl":3600}]}' \
        403 "Ops key (view+create) may not bulk-update"

    # An RRSet replace that leaves fewer records removes some, so it also needs delete (gh #1606).
    local rrset_two='{"name":"cu","type":"A","ttl":3600,"records":[{"content":"192.0.2.1"},{"content":"192.0.2.2"}]}'
    api_request_v2_with_key "$cu_secret" "PUT" "/zones/${zone_a}/rrsets" "$rrset_two" 200 "Create+update key may create an RRSet"
    api_request_v2_with_key "$cu_secret" "PUT" "/zones/${zone_a}/rrsets" \
        '{"name":"cu","type":"A","ttl":3600,"records":[{"content":"192.0.2.1"}]}' 403 "Create+update key may not shrink an RRSet"
    if api_request_v2 "GET" "/zones/${zone_a}/rrsets/cu/A" "" 200 "RRSet still readable after the refused shrink"; then
        if [[ "$(echo "$LAST_RESPONSE_BODY" | jq '.data.rrset.records | length' 2>/dev/null)" == "2" ]]; then
            increment_test; print_pass "Refused shrink left both records in place"
        else
            increment_test; print_fail "Refused shrink must leave both records in place"
        fi
    fi
    api_request_v2_with_key "$cu_secret" "PUT" "/zones/${zone_a}/rrsets" \
        '{"name":"cu","type":"A","ttl":3600,"records":[{"content":"192.0.2.8"},{"content":"192.0.2.9"}]}' 200 "Create+update key may change every record in an RRSet"
    api_request_v2 "PUT" "/zones/${zone_a}/rrsets" \
        '{"name":"cu","type":"A","ttl":3600,"records":[{"content":"192.0.2.8"}]}' 200 "Unrestricted key may shrink an RRSet"

    # A zone-scoped key is confined to its allowlist, so it cannot create new zones.
    api_request_v2_with_key "$zone_secret" "POST" "/zones" '{"name":"zonescope-create.example.com","type":"MASTER"}' 403 "Zone-scoped key may not create new zones"

    # Zone-scoped key: in-scope zone allowed, out-of-scope zone rejected.
    api_request_v2_with_key "$zone_secret" "GET" "/zones/${zone_a}" "" 200 "Zone-scoped key may access allowed zone"
    api_request_v2_with_key "$zone_secret" "GET" "/zones/${zone_b}" "" 403 "Zone-scoped key may not access other zone"
    api_request_v2_with_key "$zone_secret" "POST" "/zones/${zone_b}/records" '{"name":"x.scope-denied.apiscopetest.com","type":"A","content":"192.0.2.1","ttl":3600}' 403 "Zone-scoped key may not write to other zone"

    # The list endpoint is filtered, not rejected: only in-scope zones appear.
    if api_request_v2_with_key "$zone_secret" "GET" "/zones" "" 200 "Zone-scoped key lists zones"; then
        if echo "$LAST_RESPONSE_BODY" | jq -e '.data.zones[]? | select(.name == "scope-allowed.apiscopetest.com")' >/dev/null 2>&1; then
            increment_test; print_pass "List includes the in-scope zone"
        else
            increment_test; print_fail "List should include the in-scope zone"
        fi
        if echo "$LAST_RESPONSE_BODY" | jq -e '.data.zones[]? | select(.name == "scope-denied.apiscopetest.com")' >/dev/null 2>&1; then
            increment_test; print_fail "List must exclude the out-of-scope zone"
        else
            increment_test; print_pass "List excludes the out-of-scope zone"
        fi
    fi

    # DNSSEC key endpoints (gh #1314) follow the same scopes. Reads answer 501 without the PowerDNS API.
    local keys_read_code
    keys_read_code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-API-Key: $API_KEY" --max-time 30 \
        "${API_BASE_URL}/api/v2/zones/${zone_a}/dnssec/keys")
    [[ "$keys_read_code" == "501" ]] || keys_read_code=200
    api_request_v2_with_key "$ro_secret" "GET" "/zones/${zone_a}/dnssec/keys" "" "$keys_read_code" "Read-only key may list DNSSEC keys"
    api_request_v2_with_key "$ro_secret" "POST" "/zones/${zone_a}/dnssec/keys" '{"type":"csk","algorithm":"ecdsa256","bits":256}' 403 "Read-only key may not add a DNSSEC key"
    api_request_v2_with_key "$ro_secret" "PATCH" "/zones/${zone_a}/dnssec/keys/1" '{"active":false}' 403 "Read-only key may not toggle a DNSSEC key"
    api_request_v2_with_key "$ro_secret" "DELETE" "/zones/${zone_a}/dnssec/keys/1" "" 403 "Read-only key may not delete a DNSSEC key"
    api_request_v2_with_key "$ro_secret" "POST" "/zones/${zone_a}/dnssec/rectify" "" 403 "Read-only key may not rectify"
    api_request_v2_with_key "$ops_secret" "PATCH" "/zones/${zone_a}/dnssec/keys/1" '{"active":false}' 403 "Ops key (view+create) may not toggle a DNSSEC key"
    api_request_v2_with_key "$ops_secret" "DELETE" "/zones/${zone_a}/dnssec/keys/1" "" 403 "Ops key (view+create) may not delete a DNSSEC key"
    api_request_v2_with_key "$ops_secret" "POST" "/zones/${zone_a}/dnssec/rectify" "" 403 "Ops key (view+create) may not rectify, an update"
    api_request_v2_with_key "$zone_secret" "GET" "/zones/${zone_b}/dnssec/keys" "" 403 "Zone-scoped key may not list another zone's DNSSEC keys"
    api_request_v2_with_key "$zone_secret" "POST" "/zones/${zone_b}/dnssec/rectify" "" 403 "Zone-scoped key may not rectify another zone"

    # Cleanup seeded keys (api_key_zones rows cascade / are removed with the key)
    # and the two test zones.
    db_exec "DELETE FROM api_key_zones WHERE api_key_id IN (SELECT id FROM api_keys WHERE name IN ('scopetest-ro','scopetest-ops','scopetest-zone','scopetest-cu','scopetest-acme','scopetest-records'));" >/dev/null 2>&1 || true
    db_exec "DELETE FROM api_keys WHERE name IN ('scopetest-ro','scopetest-ops','scopetest-zone','scopetest-cu','scopetest-acme','scopetest-records');" >/dev/null 2>&1 || true
    [[ -n "$zone_a" ]] && api_request_v2 "DELETE" "/zones/${zone_a}" "" 204 "Cleanup in-scope zone" || true
    [[ -n "$zone_b" ]] && api_request_v2 "DELETE" "/zones/${zone_b}" "" 204 "Cleanup out-of-scope zone" || true
}

test_zone_overlap_guard() {
    print_section "Zone Overlap Guard (parent_zone_ownership_check)"

    # Seeds a non-ueberuser key directly in the DB (ueberusers bypass the guard);
    # skip cleanly when the DB client or credentials are unavailable.
    local mgr_id
    if ! mgr_id=$(db_exec "SELECT id FROM users WHERE username='manager' LIMIT 1;" 2>/dev/null); then
        skip "Zone overlap guard tests: database client or credentials not available to this runner"
        return 0
    fi
    if [[ -z "$mgr_id" ]]; then
        print_fail "Seeded user 'manager' not found - zone overlap guard tests cannot run"
        return 1
    fi
    mgr_id=$(echo "$mgr_id" | tr -d '[:space:]')

    local mgr_secret="overlaptest-manager-key-aaaaaaaaaaaa"
    db_exec "DELETE FROM api_keys WHERE name='overlaptest-mgr';" >/dev/null 2>&1 || true
    db_exec "INSERT INTO api_keys (name, secret_key, created_by) VALUES ('overlaptest-mgr', '$(hash_api_key "$mgr_secret")', ${mgr_id});" >/dev/null 2>&1

    # Parent zone owned by the suite's admin key user; manager does not own it.
    local parent="overlap-parent.example.com"
    local parent_id=""
    if api_request_v2 "POST" "/zones" "{\"name\":\"${parent}\",\"type\":\"MASTER\"}" 201 "Create admin-owned parent zone"; then
        parent_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi

    # child-under-parent across owners must be rejected with 409.
    if api_request_v2_with_key "$mgr_secret" "POST" "/zones" "{\"name\":\"child.${parent}\",\"type\":\"MASTER\"}" 409 "Non-owner blocked from child of another owner's zone"; then
        increment_test
        if echo "$LAST_RESPONSE_BODY" | grep -q "overlaps"; then
            print_pass "409 message mentions overlap"
        else
            print_fail "409 message should mention overlap"
        fi
    fi

    # Same owner may nest under their own zone.
    local own="overlap-mgr-own.example.com"
    local own_id="" own_child_id=""
    if api_request_v2_with_key "$mgr_secret" "POST" "/zones" "{\"name\":\"${own}\",\"type\":\"MASTER\"}" 201 "Owner may create their own zone"; then
        own_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi
    if api_request_v2_with_key "$mgr_secret" "POST" "/zones" "{\"name\":\"sub.${own}\",\"type\":\"MASTER\"}" 201 "Owner may create a child under their own zone"; then
        own_child_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    fi

    # Cleanup (admin key deletes all created zones; then drop the seeded key).
    [[ -n "$own_child_id" ]] && api_request_v2 "DELETE" "/zones/${own_child_id}" "" 204 "Cleanup own child zone" || true
    [[ -n "$own_id" ]] && api_request_v2 "DELETE" "/zones/${own_id}" "" 204 "Cleanup own zone" || true
    [[ -n "$parent_id" ]] && api_request_v2 "DELETE" "/zones/${parent_id}" "" 204 "Cleanup parent zone" || true
    db_exec "DELETE FROM api_keys WHERE name='overlaptest-mgr';" >/dev/null 2>&1 || true
}

test_api_documentation() {
    print_section "API Documentation"

    local response http_code body

    increment_test
    print_test "Swagger UI endpoint"
    response=$(curl -s -w "%{http_code}" "${API_BASE_URL}/api/docs" 2>/dev/null || echo "000")
    http_code="${response: -3}"
    body="${response%???}"
    if [[ "$http_code" == "200" ]]; then
        print_pass "Swagger UI endpoint accessible"
    elif [[ ( "$http_code" == "404" || "$http_code" == "503" ) && "$body" == *"API documentation is disabled"* ]]; then
        skip_counted "Swagger UI endpoint not available (HTTP $http_code, API docs disabled)"
    else
        print_fail "Swagger UI endpoint - Unexpected status $http_code"
    fi

    # The unversioned /api/docs/json now serves the v2 spec
    for docs_path in "/api/docs/json" "/api/docs/v2/json"; do
        increment_test
        print_test "OpenAPI spec at ${docs_path}"
        response=$(curl -s -w "%{http_code}" -H "Accept: application/json" \
            "${API_BASE_URL}${docs_path}" 2>/dev/null || echo "000")
        http_code="${response: -3}"
        body="${response%???}"

        if [[ "$http_code" != "200" ]]; then
            if [[ ( "$http_code" == "404" || "$http_code" == "503" ) && "$body" == *"API documentation is disabled"* ]]; then
                skip_counted "OpenAPI spec at ${docs_path} not available (HTTP $http_code, API docs disabled)"
            else
                print_fail "${docs_path} - Unexpected status $http_code"
            fi
            continue
        fi

        local spec_version
        spec_version=$(echo "$body" | jq -r '.info.version // empty' 2>/dev/null)
        if [[ "$spec_version" == "2.0.0" ]]; then
            print_pass "${docs_path} serves the v2 spec"
        else
            print_fail "${docs_path} - Expected info.version 2.0.0, got '${spec_version}'"
        fi

        increment_test
        print_test "OpenAPI spec at ${docs_path} documents only v2 paths"
        if echo "$body" | jq -e '[.paths | keys[] | select(startswith("/v1"))] | length == 0' >/dev/null 2>&1; then
            print_pass "${docs_path} has no v1 paths"
        else
            print_fail "${docs_path} still documents v1 paths"
        fi
    done
}

test_v1_removed() {
    print_section "Removed API v1"

    local headers http_code

    for v1_request in "GET /api/v1/zones" "POST /api/v1/zones" "GET /api/v1/users/1" "DELETE /api/v1/permission-templates/1" "GET /api/v1"; do
        local method="${v1_request%% *}"
        local path="${v1_request#* }"

        increment_test
        print_test "${method} ${path} is gone"
        headers=$(curl -s -o /dev/null -D - -X "$method" \
            -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
            "${API_BASE_URL}${path}" 2>/dev/null || echo "")
        http_code=$(echo "$headers" | awk 'NR==1 {print $2}')

        if [[ "$http_code" != "410" ]]; then
            print_fail "${method} ${path} - Expected 410, got ${http_code:-000}"
            continue
        fi

        if echo "$headers" | grep -qi 'successor-version'; then
            print_pass "${method} ${path} returns 410 with a v2 pointer"
        else
            print_fail "${method} ${path} returned 410 without a successor-version Link header"
        fi
    done

    increment_test
    print_test "Removed v1 endpoint keeps the v1 error shape"
    local body
    body=$(curl -s -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v1/zones" 2>/dev/null || echo "")
    if echo "$body" | jq -e '.error == true and (.message | contains("/api/v2"))' >/dev/null 2>&1; then
        print_pass "410 body reports the error and points at /api/v2"
    else
        print_fail "410 body should be {error:true, message:...} mentioning /api/v2"
    fi
}

##############################################################################
# Test: Change requests (approval.enabled)
##############################################################################

test_change_requests() {
    print_section "Change Requests API Tests"

    # The feature is opt-in: every endpoint answers 404 while approval.enabled is off
    local probe_code
    probe_code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-API-Key: $API_KEY" -H "Accept: application/json" \
        "${API_BASE_URL}/api/v2/change-requests" 2>/dev/null || echo "000")
    if [[ "$probe_code" == "404" ]]; then
        skip "Change request tests: approval.enabled is off (GET /change-requests answered 404)"
        return 0
    fi

    local zone_id=""
    if api_request_v2 "POST" "/zones" '{"name":"change-request-test.example.com","type":"MASTER"}' 201 "Create test zone for change requests"; then
        zone_id=$(extract_json_field "$LAST_RESPONSE_BODY" "zone_id")
    else
        print_fail "Failed to create test zone - skipping change request tests"
        return 1
    fi

    # An admin key may file even though its own writes stay direct
    local request_id=""
    local file_body='{"comment":"api suite","actions":[{"op":"add","record":{"name":"www","type":"A","content":"192.0.2.77","ttl":3600}}]}'
    if api_request_v2 "POST" "/zones/${zone_id}/change-requests" "$file_body" 201 "File an add change request"; then
        request_id=$(echo "$LAST_RESPONSE_BODY" | jq -r '.data.change_request.id')
        assert_json "Filed request is pending" "$LAST_RESPONSE_BODY" '.data.change_request.status' "pending"
        assert_json "Filed request stores the add action" "$LAST_RESPONSE_BODY" '.data.change_request.actions[0].op' "add"
        assert_json "Filed request names the zone" "$LAST_RESPONSE_BODY" '.data.change_request.zone_name' "change-request-test.example.com"
    fi

    if [[ -n "$request_id" && "$request_id" != "null" ]]; then
        api_request_v2 "GET" "/zones/${zone_id}/records?type=A" "" 200 "Record is not written before approval" || true
        assert_json "No A record exists while the request is pending" "$LAST_RESPONSE_BODY" '[.data.records[]? | select(.content=="192.0.2.77")] | length' "0"

        api_request_v2 "GET" "/change-requests?zone_id=${zone_id}" "" 200 "List pending change requests for the zone" || true
        assert_json "Pending list contains the filed request" "$LAST_RESPONSE_BODY" "[.data.change_requests[] | select(.id==${request_id})] | length" "1"

        api_request_v2 "GET" "/change-requests/${request_id}" "" 200 "Get the change request" || true
        assert_json "Detail carries stale_actions" "$LAST_RESPONSE_BODY" '.data.stale_actions | length' "0"
        assert_json "Detail carries base_serial_mismatch" "$LAST_RESPONSE_BODY" '.data.base_serial_mismatch' "false"

        api_request_v2 "POST" "/change-requests/${request_id}/approve" '{"comment":"ok"}' 200 "Approve the change request" || true
        assert_json "Approved request is applied" "$LAST_RESPONSE_BODY" '.data.change_request.status' "approved"
        assert_json "Reviewer is recorded" "$LAST_RESPONSE_BODY" '.data.change_request.reviewer.id != null' "true"

        api_request_v2 "GET" "/zones/${zone_id}/records?type=A" "" 200 "Record exists after approval" || true
        assert_json "Approved add wrote the A record" "$LAST_RESPONSE_BODY" '[.data.records[]? | select(.content=="192.0.2.77")] | length' "1"

        api_request_v2 "POST" "/change-requests/${request_id}/approve" "" 409 "Approving a decided request is refused" || true
    fi

    # A mixed body is refused before anything is filed
    api_request_v2 "POST" "/zones/${zone_id}/change-requests" '{"actions":[{"op":"zone_delete"},{"op":"delete","record_id":1}]}' 400 "zone_delete must be the only action" || true
    assert_json "Mixed body message" "$LAST_RESPONSE_BODY" '.message' "Only one action per change request is supported"

    api_request_v2 "DELETE" "/zones/${zone_id}" "" 204 "Cleanup change request test zone" || true
}

main() {
    trap delete_created_zones EXIT
    print_header "PowerAdmin API v2 Test Suite"

    load_config
    resolve_admin_user_id

    # Clean up leftover data from previous test runs
    cleanup_existing_test_zones
    cleanup_existing_test_crud_user

    echo -e "\n${YELLOW}Starting tests...${NC}\n"

    # Run test suites. The docs and removed-v1 checks are independent of test
    # data, so they run first and still report if a later suite aborts the run.
    # errexit is suspended inside each suite (it is called left of ||), so every
    # assertion runs and is tallied; keep running the rest.
    test_api_documentation || true
    test_v1_removed || true
    test_rrsets || true
    test_record_listing || true
    test_zone_user_listing || true
    test_ptr_autocreation || true
    test_ptr_update || true
    test_ttl_defaults || true
    test_bulk_operations || true
    test_disabled_records || true
    test_master_port_syntax || true
    test_zone_status_codes || true
    test_groups || true
    test_group_listing || true
    test_zone_owners || true
    test_zone_metadata || true
    test_zone_dnssec || true
    test_capabilities || true
    test_server_status || true
    test_metrics || true
    test_zone_dnssec_keys || true
    test_users_crud || true
    test_zone_templates || true
    test_zone_template_listing || true
    test_zone_create_shadowed_records || true
    test_permission_listing || true
    test_users_ldap_sync || true
    test_users_perm_templ_validation || true
    test_users_self_edit_guard || true
    test_limited_user_gates || true
    test_api_key_scopes || true
    test_zone_overlap_guard || true
    test_change_requests || true

    # Cleanup
    cleanup

    # Print summary
    print_header "Test Summary"
    echo -e "Total Tests: ${TOTAL_TESTS}"
    echo -e "${GREEN}Passed: ${PASSED_TESTS}${NC}"
    echo -e "${RED}Failed: ${FAILED_TESTS}${NC}"
    echo -e "${YELLOW}Skipped: ${SKIPPED_TESTS}${NC}"

    local pass_rate=0
    if [[ $TOTAL_TESTS -gt 0 ]]; then
        pass_rate=$((PASSED_TESTS * 100 / TOTAL_TESTS))
    fi
    echo -e "Pass Rate: ${pass_rate}%"

    local unaccounted=$((TOTAL_TESTS - PASSED_TESTS - FAILED_TESTS - SKIPPED_TESTS))
    if [[ $unaccounted -ne 0 ]]; then
        echo -e "${RED}${unaccounted} test(s) were started but never passed, failed or skipped${NC}"
        exit 1
    fi

    # Exit with error if any tests failed
    if [[ $FAILED_TESTS -gt 0 ]]; then
        exit 1
    fi

    if [[ $SKIPPED_TESTS -gt 0 ]]; then
        echo -e "\n${GREEN}All executed tests passed${NC} ${YELLOW}(${SKIPPED_TESTS} skipped)${NC}\n"
    else
        echo -e "\n${GREEN}All tests passed!${NC}\n"
    fi
}

# Run main function
main "$@"
