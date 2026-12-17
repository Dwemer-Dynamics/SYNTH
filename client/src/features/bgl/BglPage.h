// The flat reader retains actor handles and history revisions outside the browser.
#pragma once

#include "protocol/json.hpp"

#include <cstdint>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

struct BglRead {
    std::uint64_t opening{}, ticket{}, page{};
    std::string actor, revision;

    // Bind the requested page to the exact context acknowledged for this opening.
    template<class Receipt>
    json::Value request(const Receipt& argReceipt) const {
        return json::Value::Object{{"type", "bgl.page.v1"}, {"session_id", argReceipt.session_id},
            {"playthrough_id", argReceipt.playthrough_id}, {"context_request_id", argReceipt.context_request_id},
            {"generation", argReceipt.generation.value()}, {"context_sequence", argReceipt.sequence},
            {"opening", opening}, {"request_id", ticket}, {"page", page}, {"actor", actor}, {"revision", revision}};
    }
};

struct BglPage {
    json::Value::Array rows;
    std::vector<std::string> actors;
    std::string revision;
    bool more{};

    static BglPage decode(std::string_view argBody, const json::Value& argExpected);
};

}  // namespace synth
