#pragma once

#include "client/menu_bridge_codec.hpp"

#include <algorithm>
#include <optional>
#include <string>
#include <utility>

namespace synth::client {

// Keep one owner beside the codec. Only run() executes on the network worker.
class MenuProfileRequest final {
    using Bridge = core::MenuBridge;
    using Action = Bridge::Action;
    using Codec = MenuBridgeCodec;
    using Value = json::Value;
    using Object = Value::Object;
    static constexpr std::uint64_t max_profile = 2147483647;

public:
    // Produced by the flat v2 session from a completed context, never from the page.
    struct Binding {
        std::string session_id, playthrough_id, context_request_id;
        core::RuntimeGeneration generation;
        std::uint64_t sequence{};
        core::SceneIdentity scene;
        Bridge::Actor actor;
        bool operator==(const Binding&) const = default;
    };

    class Job final {
        friend class MenuProfileRequest;
        Bridge::Ticket ticket_;
        Binding binding_;
        core::CancellationToken token_;
        std::optional<Codec::Profile> result_;
        bool spent_{};

        Job(const Bridge::Ticket& ticket, Binding binding, core::CancellationToken token)
            : ticket_(ticket), binding_(std::move(binding)), token_(std::move(token)) {}

    public:
        Job(Job&&) = default;
        Job(const Job&) = delete;

        // latest() returns an optional copied Binding. The injected POST must never retry.
        template<class Latest, class Post>
        void run(Latest&& latest, Post&& post) noexcept {
            if (std::exchange(spent_, true) || token_.is_cancelled()) return;
            try {
                const auto& cmd = ticket_.command;
                const auto& actor = binding_.actor;
                const auto generation = binding_.generation.value();
                const auto type = cmd.action == Action::read_profile ? "profile.read" :
                                  cmd.action == Action::assign ? "profile.assign" :
                                  cmd.action == Action::roleplay ? "profile.roleplay" :
                                  cmd.action == Action::bgl ? "profile.bgl" : "profile.middle_term";
                Object echo{{"type", type}, {"session_id", binding_.session_id},
                            {"playthrough_id", binding_.playthrough_id}, {"generation", generation},
                            {"context_request_id", binding_.context_request_id}, {"context_sequence", binding_.sequence},
                            {"request_id", "profile:" + std::to_string(generation) + ":" +
                                std::to_string(cmd.opening.serial) + ":" + std::to_string(cmd.request)},
                            {"form_id", core::runtime_form_text(actor.form)}, {"origin_plugin", actor.plugin}};
                if (!actor.runtime_id.empty()) echo.emplace_back("runtime_actor_id", actor.runtime_id);
                auto request = echo;
                if (cmd.action != Action::read_profile) request.emplace_back("expected_revision", cmd.revision);
                if (cmd.action == Action::assign) request.emplace_back("profile", cmd.profile);
                if (cmd.action == Action::middle_term || cmd.action == Action::bgl)
                    request.emplace_back("enabled", cmd.enabled.value());
                if (cmd.action == Action::roleplay) {
                    const auto& fields = cmd.roleplay.value();
                    request.emplace_back("roleplay", Object{{"personality", fields[0]}, {"background", fields[1]},
                                                            {"speech", fields[2]}, {"goals", fields[3]}});
                }
                auto body = json::write(std::move(request), {.maximum_bytes = 20480});
                if (latest() != binding_ || token_.is_cancelled()) return;
                const auto [status, response] = post("dialogue/profile", std::move(body));
                if (status != 200 || token_.is_cancelled()) return;
                auto profile = decode(response, echo, cmd);
                if (profile && latest() == binding_ && !token_.is_cancelled()) result_ = std::move(profile);
            } catch (...) {
                // Transport errors and malformed replies are uncertain outcomes. Require a new read.
            }
        }
    };

    MenuProfileRequest() = default;
    MenuProfileRequest(const MenuProfileRequest&) = delete;
    MenuProfileRequest& operator=(const MenuProfileRequest&) = delete;

    // Consume each codec dispatch once, including refusals and queue failures.
    [[nodiscard]] std::optional<Job> begin(const Bridge::Ticket& ticket, Binding binding, core::CancellationToken token) {
        const auto& cmd = ticket.command;
        const auto order = std::pair{cmd.opening.serial, cmd.request};
        if (!cmd.opening.serial || !cmd.request || order <= last_) return {};
        last_ = order;
        const auto grant = std::exchange(grant_, std::nullopt);
        if (token.is_cancelled() || token.generation() != binding.generation ||
            cmd.opening.generation != binding.generation || !cmd.row || cmd.row > 16 || !cmd.text.empty() ||
            ticket.playthrough != binding.playthrough_id || ticket.scene != binding.scene ||
            ticket.actor != binding.actor || !valid(binding)) return {};
        if (cmd.action == Action::read_profile) {
            if (cmd.profile || cmd.enabled || !cmd.revision.empty() || cmd.roleplay) return {};
        } else {
            if (!grant || grant->binding != binding || grant->opening != cmd.opening ||
                grant->revision != cmd.revision) return {};
            if (cmd.action == Action::assign) {
                if (cmd.enabled || cmd.roleplay || !std::ranges::contains(grant->slots, cmd.profile)) return {};
            } else if (cmd.action == Action::roleplay) {
                if (cmd.enabled || cmd.profile || !cmd.roleplay || !grant->roleplay) return {};
            } else if (cmd.action == Action::bgl) {
                if (cmd.profile || !cmd.enabled || cmd.roleplay || !grant->bgl) return {};
            } else if (cmd.action != Action::middle_term || cmd.profile || !cmd.enabled || cmd.roleplay) return {};
        }
        return Job(ticket, std::move(binding), std::move(token));
    }

    // Always settle the original ticket, even on stale results, to release the bridge write lock.
    [[nodiscard]] std::string finish(Codec& codec, const core::RuntimeSnapshot& now, Job job,
                                     const std::optional<Binding>& latest) {
        const auto& cmd = job.ticket_.command;
        const auto* data = job.result_ && !job.token_.is_cancelled() && latest == job.binding_ &&
            last_ == std::pair{cmd.opening.serial, cmd.request} ? &*job.result_ : nullptr;
        auto reply = codec.finish_profile(now, job.ticket_, data);
        if (data && !data->locked && !reply.empty()) {
            grant_.emplace(Grant{std::move(job.binding_), cmd.opening, data->revision, {},
                                 data->roleplay && *data->roleplay, data->bgl.has_value()});
            for (const auto& slot : data->slots) grant_->slots.push_back(slot.id);
        }
        return reply;
    }

    // Separate read with no revision or grant. Only the frozen placed actor can be addressed.
    template<class Current, class Post>
    static std::string portrait(const Binding& b, Bridge::Opening opening, std::uint32_t row,
                                Current current, Post post, std::optional<bool>* missing = nullptr) {
        // Automatic checks need an explicit answer. Never infer absence from a failed thumbnail read.
        if (missing) missing->reset();
        if (!valid(b) || !opening.serial || opening.generation != b.generation ||
            !row || row > 16 || core::runtime_form_id(b.actor.form)) return {};
        Object echo{{"type", missing ? "profile.portrait.missing" : "profile.portrait.read"}, {"session_id", b.session_id},
            {"playthrough_id", b.playthrough_id}, {"generation", b.generation.value()},
            {"context_request_id", b.context_request_id}, {"context_sequence", b.sequence},
            {"request_id", "portrait:" + std::to_string(b.generation.value()) + ":" +
                std::to_string(opening.serial) + ":" + std::to_string(row)},
            {"form_id", core::runtime_form_text(b.actor.form)}, {"origin_plugin", b.actor.plugin}};
        auto body = json::write(echo, {.maximum_bytes = 4096});
        if (!current()) return {};
        const auto [status, response] = post("dialogue/profile", std::move(body));
        if (status != 200 || !current()) return {};
        const auto root = json::parse(response, {131072, 4, 32768, 1, 11});
        const auto* ok = root.find("ok");
        const auto* data = root.find("data");
        if (!ok || !ok->as_bool() || root.as_object().size() != 11 ||
            !data || data->as_object().size() != 1) return {};
        for (const auto& [key, expected] : echo) {
            const auto* field = root.find(key);
            if (!field || *field != expected) return {};
        }
        if (missing) {
            if (const auto* absent = data->find("missing"); absent && current()) *missing = absent->as_bool();
            return {};
        }
        const auto* image = data->find("jpeg_base64");
        if (!image || image->is_null() || !thumbnail(image->as_string()) || !current()) return {};
        return image->as_string();
    }

private:
    // Check canonical padding and the baseline JPEG frame produced by GD before page decode.
    static bool thumbnail(std::string_view s) {
        constexpr std::string_view alphabet =
            "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
        if (s.empty() || s.size() > 32768 || s.size() % 4) return false;
        std::vector<unsigned char> bytes;
        bytes.reserve(s.size() / 4 * 3);
        const auto padding = s.ends_with("==") ? 2U : s.ends_with("=") ? 1U : 0U;
        unsigned bits{}, buffer{};
        for (char c : s.substr(0, s.size() - padding)) {
            const auto digit = alphabet.find(c);
            if (digit == alphabet.npos) return false;
            buffer = (buffer << 6) | static_cast<unsigned>(digit);
            bits += 6;
            if (bits >= 8) {
                bits -= 8;
                bytes.push_back(static_cast<unsigned char>(buffer >> bits));
            }
        }
        if ((buffer & ((1U << bits) - 1)) || bytes.size() < 4) return false;
        const auto word = [&](std::size_t i) { return bytes[i] * 256 + bytes[i + 1]; };
        if (word(0) != 0xffd8 || word(bytes.size() - 2) != 0xffd9) return false;
        unsigned components{};
        bool quantization{}, huffman{};
        for (std::size_t i = 2; i + 4 <= bytes.size();) {
            if (bytes[i++] != 0xff) return false;
            const auto marker = bytes[i++];
            const auto length = static_cast<std::size_t>(word(i));
            if (length < 2 || i + length > bytes.size() - 2) return false;
            if (marker == 0xc0) {
                if (components || length < 11 || bytes[i + 2] != 8 || word(i + 3) < 1 || word(i + 3) > 192 ||
                    word(i + 5) < 1 || word(i + 5) > 128 || length != 8U + 3U * bytes[i + 7]) return false;
                components = bytes[i + 7];
                if (components != 1 && components != 3) return false;
            } else if (marker == 0xda) {
                if (!components || !quantization || !huffman || length != 6U + 2U * components ||
                    bytes[i + 2] != components ||
                    i + length >= bytes.size() - 2) return false;
                // No extra frames, dimension overrides or trailing images.
                for (i += length; i < bytes.size() - 2; ++i) {
                    if (bytes[i] == 0xff && bytes[++i] != 0) return false;
                }
                return true;
            } else if (marker == 0xdb && length >= 67) quantization = true;
            else if (marker == 0xc4 && length >= 20) huffman = true;
            else if (marker != 0xfe && (marker < 0xe0 || marker > 0xef)) return false;
            i += length;
        }
        return false;
    }

    struct Grant {
        Binding binding;
        Bridge::Opening opening;
        std::string revision;
        std::vector<std::uint64_t> slots;
        bool roleplay{};  // the server sent editable roleplay text with this revision
        bool bgl{};       // the server sent this NPC's Background Life roster state
    };
    std::optional<Grant> grant_;
    std::pair<std::uint64_t, std::uint64_t> last_{};

    static bool valid(const Binding& binding) {
        const auto id = [](std::string_view s) {
            constexpr std::string_view first = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
            return !s.empty() && s.size() <= 128 && first.contains(s.front()) &&
                std::ranges::all_of(s, [&](char c) { return first.contains(c) || std::string_view("._:-").contains(c); });
        };
        const auto& actor = binding.actor;
        const auto& plugin = actor.plugin;
        if (!id(binding.session_id) || !id(binding.context_request_id) || !id(binding.playthrough_id) ||
            binding.playthrough_id == "unknown" || binding.playthrough_id.starts_with("unbound:") ||
            !binding.sequence || binding.sequence > core::RuntimeGeneration::maximum_wire_value ||
            !actor.form || actor.form == 0x14 || plugin.size() < 5 || plugin.size() > 255 ||
            std::ranges::any_of(plugin, [](unsigned char c) { return c < 32 || c == '/' || c == '\\'; })) return false;
        auto ext = plugin.substr(plugin.size() - 4);
        for (auto& c : ext) if (c >= 'A' && c <= 'Z') c = static_cast<char>(c + ('a' - 'A'));
        if (ext != ".esm" && ext != ".esp" && ext != ".esl") return false;
        return core::runtime_form_id(actor.form) ? core::parse_runtime_actor_id(actor.runtime_id).has_value()
                                                 : actor.runtime_id.empty();
    }

    // Missing fields, wrong JSON types and duplicate keys all fail at the worker boundary.
    static std::optional<Codec::Profile> decode(std::string_view raw, const Object& echo, const Bridge::Command& cmd) {
        const auto root = json::parse(raw, {131072, 6, 4096, 256, 12});
        const auto field = [](const Value& obj, std::string_view key) -> const Value& {
            if (const auto* value = obj.find(key)) return *value;
            throw std::invalid_argument{"missing profile field"};
        };
        if (root.as_object().size() != echo.size() + 2 || !field(root, "ok").as_bool()) return {};
        for (const auto& [key, expected] : echo) if (field(root, key) != expected) return {};
        const auto& data = field(root, "data");
        const auto* roleplay = data.find("roleplay");
        const auto* bgl = data.find("bgl");
        if (data.as_object().size() != 7U + (roleplay ? 1U : 0U) + (bgl ? 1U : 0U) || (bgl && !roleplay)) return {};
        const auto text = [&](const Value& obj, std::string_view key) {
            const auto& s = field(obj, key).as_string();
            if (s.contains('\0') || s.find_first_not_of(" \t\r\n\v\f") == std::string::npos)
                throw std::invalid_argument{"invalid profile text"};
            return s;
        };
        const auto slot = [&](const Value& item) {
            const auto id = field(item, "id").as_uint64();
            if (item.as_object().size() != 2 || !id || id > max_profile)
                throw std::invalid_argument{"invalid profile slot"};
            return Codec::Slot{id, text(item, "label")};
        };
        Codec::Profile out;
        out.revision = text(data, "revision");
        if (out.revision.size() != 64 || out.revision.find_first_not_of("0123456789abcdef") != std::string::npos ||
            out.revision == cmd.revision) return {};
        out.locked = field(data, "locked").as_bool();
        out.profile = slot(field(data, "profile"));
        const auto& middle = field(data, "middleTerm");
        const auto& random = field(data, "random");
        if (middle.as_object().size() != 1 || random.as_object().size() != 1) return {};
        out.middle_term = field(middle, "on").as_bool();
        out.random = field(random, "on").as_bool();
        if ((cmd.action != Action::read_profile && out.locked) ||
            (cmd.action == Action::assign && out.profile.id != cmd.profile) ||
            (cmd.action == Action::middle_term && out.middle_term != cmd.enabled)) return {};
        for (const auto& item : field(data, "slots").as_array()) {
            auto entry = slot(item);
            if (std::ranges::contains(out.slots, entry.id, &Codec::Slot::id) ||
                (entry.id == out.profile.id && entry.label != out.profile.label)) return {};
            out.slots.push_back(std::move(entry));
        }
        for (const auto& item : field(data, "connectors").as_array()) {
            if (item.as_object().size() != 2 || out.connectors.size() == 4) return {};
            out.connectors.push_back({text(item, "role"), text(item, "label")});
        }
        if (roleplay) {
            out.roleplay.emplace();
            if (!roleplay->is_null()) {
                if (roleplay->as_object().size() != 4) return {};
                Bridge::Roleplay fields;
                const std::array<const char*, 4> keys{"personality", "background", "speech", "goals"};
                for (std::size_t i = 0; i < keys.size(); ++i) {
                    fields[i] = field(*roleplay, keys[i]).as_string();
                    if (fields[i].size() > Bridge::roleplay_limit || fields[i].contains('\0')) return {};
                }
                *out.roleplay = std::move(fields);
            }
        }
        if (bgl) {
            if (bgl->as_object().size() != 1) return {};
            out.bgl = field(*bgl, "on").as_bool();
        }
        if ((cmd.action == Action::roleplay && (!out.roleplay || *out.roleplay != cmd.roleplay)) ||
            (cmd.action == Action::bgl && out.bgl != cmd.enabled)) return {};
        return out;
    }
};

}  // namespace synth::client
