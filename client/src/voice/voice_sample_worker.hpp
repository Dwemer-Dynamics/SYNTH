#pragma once

#include "core/cancellation.hpp"
#include "net/http.hpp"
#include "protocol/json.hpp"
#include "voice/voice_sample_resolver.hpp"
#include "voice/VoiceProgress.h"

#if defined(_WIN32)
#include "net/winhttp_transport.hpp"
#endif

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <filesystem>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <stdexcept>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace synth::voice {

inline constexpr std::string_view voice_types_path = "/api/v1/tts/voice-types";
inline constexpr std::size_t max_voice_types = 8192;

enum class VoiceTypesWireStyle : unsigned char {
    combined,
    voice_types,
    voice_ids,
};

enum class VoiceSyncAction : unsigned char {
    skip_ready,
    import_direct,
    probe_then_import,
};

struct VoiceTypesReportResult final {
    bool supported{};
    VoiceTypesWireStyle style{VoiceTypesWireStyle::combined};
    std::optional<std::set<std::string>> missing;
};

[[nodiscard]] inline std::vector<std::string> collect_voice_ids(const SampleIndex::Samples& samples) {
    std::set<std::string> unique;
    for (const auto& [voice, sample] : samples) {
        auto id = lower(voice.empty() ? sample.voice_id : voice);
        if (!safe_component(id)) continue;
        unique.insert(std::move(id));
        if (unique.size() >= max_voice_types) break;
    }
    return {unique.begin(), unique.end()};
}

[[nodiscard]] inline std::string encode_voice_types_request(
    const std::vector<std::string>& voice_types,
    bool final_report,
    std::uint64_t unavailable = 0,
    VoiceTypesWireStyle style = VoiceTypesWireStyle::combined) {
    json::Value::Array list;
    list.reserve(std::min(voice_types.size(), max_voice_types));
    for (const auto& raw : voice_types) {
        auto id = lower(raw);
        if (!safe_component(id)) continue;
        list.emplace_back(std::move(id));
        if (list.size() >= max_voice_types) break;
    }
    json::Value::Object body;
    if (style == VoiceTypesWireStyle::combined) {
        body.emplace_back("type", "tts.voice_types");
        body.emplace_back("voice_types", list);
        body.emplace_back("voice_ids", std::move(list));
    } else if (style == VoiceTypesWireStyle::voice_types) {
        body.emplace_back("voice_types", std::move(list));
    } else {
        body.emplace_back("type", "tts.voice_types");
        body.emplace_back("voice_ids", std::move(list));
    }
    body.emplace_back("final", final_report);
    if (final_report || unavailable > 0) {
        body.emplace_back("unavailable", unavailable);
    }
    return json::write(json::Value{std::move(body)});
}

[[nodiscard]] inline std::optional<std::set<std::string>> parse_missing_voice_types(std::string_view body) {
    try {
        const auto parsed = json::parse(body);
        if (!parsed.is_object()) return std::nullopt;
        const auto* missing = parsed.find("missing");
        if (!missing || !missing->is_array()) return std::nullopt;
        std::set<std::string> out;
        for (const auto& entry : missing->as_array()) {
            if (!entry.is_string()) continue;
            auto id = lower(entry.as_string());
            if (safe_component(id)) out.insert(std::move(id));
        }
        return out;
    } catch (...) {
        return std::nullopt;
    }
}

[[nodiscard]] inline VoiceTypesReportResult post_voice_types(
    client::IHttpTransport& transport,
    const std::vector<std::string>& voice_types,
    bool final_report,
    std::uint64_t unavailable,
    const client::Cancelled& cancelled,
    std::optional<VoiceTypesWireStyle> preferred_style = std::nullopt) noexcept {
    try {
        if (cancelled && cancelled()) return {};
        std::vector<VoiceTypesWireStyle> styles;
        if (preferred_style) {
            styles.push_back(*preferred_style);
        } else {
            styles = {VoiceTypesWireStyle::combined, VoiceTypesWireStyle::voice_types, VoiceTypesWireStyle::voice_ids};
        }
        for (const auto style : styles) {
            if (cancelled && cancelled()) return {};
            client::HttpRequest request;
            request.method = client::HttpMethod::post;
            request.target = std::string{voice_types_path};
            request.content_type = "application/json";
            request.body = encode_voice_types_request(voice_types, final_report, unavailable, style);
            request.timeout_ms = 15'000;
            request.accept = "application/json";
            request.maximum_response_bytes = 512U * 1024U;
            const auto result = transport.send(request, cancelled);
            if (cancelled && cancelled()) return {};
            if (!result.delivered()) return {};
            if (result.response.status == 200) {
                return {true, style, parse_missing_voice_types(result.response.body)};
            }
            if (result.response.status == 400 && !preferred_style) continue;
            // Older servers (404/405) or transient failures (5xx) fall back cleanly to /vsx.php.
            return {};
        }
        return {};
    } catch (...) {
        return {};
    }
}

[[nodiscard]] inline VoiceSyncAction voice_sync_action(
    bool bulk, const std::string& voice, const VoiceTypesReportResult& report) noexcept {
    if (!bulk || !report.supported || !report.missing) return VoiceSyncAction::probe_then_import;
    return report.missing->contains(voice) ? VoiceSyncAction::import_direct : VoiceSyncAction::skip_ready;
}

[[nodiscard]] inline bool should_finalize_voice_types(
    bool bulk, const VoiceTypesReportResult& initial, std::uint64_t failed, bool cancelled) noexcept {
    return bulk && initial.supported && failed == 0 && !cancelled;
}

inline constexpr std::array<std::uint32_t, 3> voice_retry_backoff_ms{1000, 3000, 8000};
inline constexpr std::size_t voice_max_consecutive_service_failures = 3;

[[nodiscard]] inline bool is_transient_voice_status(std::uint32_t status) noexcept {
    return status == 408 || status == 409 || status == 429 || status >= 500;
}

[[nodiscard]] inline std::uint32_t voice_request_failure_backoff_seconds(std::uint32_t failures) noexcept {
    if (failures <= 1) return 15;
    if (failures == 2) return 60;
    return 300;
}

[[nodiscard]] inline std::uint64_t compute_unavailable_voice_count(
    const std::vector<std::string>& known_voice_types,
    const SampleIndex::Samples& samples) {
    std::set<std::string> unavailable;
    for (const auto& raw : known_voice_types) {
        auto id = lower(raw);
        if (!safe_component(id)) continue;
        if (!samples.contains(id)) unavailable.insert(std::move(id));
    }
    return static_cast<std::uint64_t>(unavailable.size());
}

enum class VoiceExchangeOutcome : unsigned char {
    succeeded,
    not_found,
    transient_failure,
    cancelled,
};

template <class AttemptFn, class SleepFn>
[[nodiscard]] inline VoiceExchangeOutcome retry_voice_exchange(
    AttemptFn&& attempt,
    const client::Cancelled& cancelled,
    SleepFn&& sleep_ms) {
    for (std::size_t index = 0;; ++index) {
        if (cancelled && cancelled()) return VoiceExchangeOutcome::cancelled;
        const auto outcome = attempt(index);
        if (outcome != VoiceExchangeOutcome::transient_failure) return outcome;
        if (index >= voice_retry_backoff_ms.size()) return VoiceExchangeOutcome::transient_failure;
        if (cancelled && cancelled()) return VoiceExchangeOutcome::cancelled;
        sleep_ms(voice_retry_backoff_ms[index]);
        if (cancelled && cancelled()) return VoiceExchangeOutcome::cancelled;
    }
}

#if defined(_WIN32)

// Owns a separate connection and worker: bulk cloning cannot occupy dialogue/speech lanes.
class SampleWorker final {
public:
    SampleWorker(const std::string& url, std::uint32_t connect_timeout,
                 core::CancellationToken generation, std::string session_id,
                 std::filesystem::path data_root = {})
        : transport_{url, connect_timeout}, generation_{std::move(generation)},
          session_id_{std::move(session_id)}, data_root_{std::move(data_root)}, worker_{[this] { run(); }} {}

    ~SampleWorker() {
        request_stop();
        transport_.cancel_all();
        if (worker_.joinable()) worker_.join();
    }

    void configure(std::vector<std::string> plugins) {
        std::scoped_lock lock{mutex_};
        plugins_ = std::move(plugins);
    }

    void set_known_voice_types(std::vector<std::string> voice_types) {
        std::scoped_lock lock{mutex_};
        known_voice_types_ = std::move(voice_types);
    }

    void request(std::string voice, std::string actor) {
        voice = lower(std::move(voice));
        if (!safe_component(voice) || generation_.is_cancelled()) return;
        std::scoped_lock lock{mutex_};
        const auto now = std::chrono::steady_clock::now();
        if (jobs_.size() >= 16 || (attempted_.contains(voice) && attempted_[voice] > now)) return;
        attempted_[voice] = now + std::chrono::minutes{5};
        jobs_.push_back({std::move(voice), std::move(actor), false});
        changed_.notify_one();
    }

    void request_all() {
        std::scoped_lock lock{mutex_};
        if (bulk_queued_ || generation_.is_cancelled()) return;
        if (plugins_.empty()) { status_ = "Connect SYNTH before importing voices."; return; }
        bulk_queued_ = true;
        jobs_.push_back({{}, {}, true});
        status_ = "Voice import queued";
        changed_.notify_one();
    }

    void cancel() {
        // Dequeue and epoch capture share this lock. A retired job must never see the new epoch.
        std::scoped_lock lock{mutex_};
        epoch_.fetch_add(1, std::memory_order_release);
        const bool had_jobs = active_ || !jobs_.empty();
        jobs_.clear();
        attempted_.clear();
        failure_counts_.clear();
        bulk_queued_ = false;
        if (!had_jobs) return;
        if (active_) progress_.phase = Phase::cancelling;
        else progress_ = {Phase::cancelled};
        status_ = active_ ? "Cancelling voice import; saved samples are kept."
                          : "Voice import cancelled; saved samples are kept.";
        changed_.notify_one();
    }

    void request_stop() noexcept {
        stopping_.store(true, std::memory_order_release);
        changed_.notify_one();
    }

    [[nodiscard]] Progress progress(const core::CancellationToken& session) const {
        std::scoped_lock lock{mutex_};
        if (!generation_.same_owner(session) || generation_.is_cancelled() || stopping_) return {};
        if (plugins_.empty() && !active_ && jobs_.empty()) return {};
        // A retry belongs to the new epoch even while the previous exchange drains.
        if (!jobs_.empty() && (!active_ || progress_.phase == Phase::cancelling))
            return {Phase::queued, jobs_.front().all, bulk_queued_};
        auto result = progress_;
        result.bulkPending = bulk_queued_;
        return result;
    }

    std::string status() const {
        std::scoped_lock lock{mutex_};
        return status_;
    }

private:
    using Phase = Progress::Phase;
    struct Job { std::string voice, actor; bool all{}; };
    class ServiceError final : public std::runtime_error {
    public:
        using std::runtime_error::runtime_error;
    };

    // Uploads a versioned envelope and checks ownership before accepting a saved/ready result.
    // Retries transient transport/server failures with bounded exponential backoff.
    bool exchange(const Sample& sample, const std::string& actor, bool probe,
                  const client::Cancelled& cancelled) {
        std::string last_service_error;
        const auto bytes = probe ? std::string{} : SampleIndex::read(sample);
        const auto outcome = retry_voice_exchange(
            [&](std::size_t) -> VoiceExchangeOutcome {
                const auto request_id = "voice:" + std::to_string(generation_.generation().value()) + ":" +
                                        std::to_string(++sequence_);
                const auto metadata = json::write(json::Value::Object{
                    {"schema", "synth.voice_sample.v2"}, {"request_id", request_id},
                    {"session_id", session_id_}, {"generation", generation_.generation().value()},
                    {"actor_name", actor}, {"original_name", sample.original_name},
                    {"voice_id", sample.voice_id}, {"game", "fo4"},
                    {"mode", probe ? "probe" : "import"},
                    {"compression", sample.compressed ? "zlib" : "none"},
                    {"unpacked_bytes", static_cast<std::uint64_t>(sample.unpacked_bytes)}});
                const auto boundary = "SYNTHVoiceBoundary" + std::to_string(GetCurrentProcessId()) +
                                      std::to_string(sequence_);
                std::string body = "--" + boundary + "\r\nContent-Disposition: form-data; name=\"metadata\"\r\n\r\n" + metadata + "\r\n";
                if (!probe) {
                    body += "--" + boundary + "\r\nContent-Disposition: form-data; name=\"file\"; filename=\"sample.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n";
                    body += bytes;
                    body += "\r\n";
                }
                body += "--" + boundary + "--\r\n";
                if (cancelled()) return VoiceExchangeOutcome::cancelled;
                const auto result = transport_.send(client::HttpRequest{
                    .method = client::HttpMethod::post, .target = "/vsx.php",
                    .content_type = "multipart/form-data; boundary=" + boundary,
                    .body = std::move(body), .timeout_ms = 35'000,
                    .accept = "application/json", .maximum_response_bytes = 16'384}, cancelled);
                if (cancelled()) return VoiceExchangeOutcome::cancelled;
                if (!result.delivered()) {
                    last_service_error = "Voice server unavailable or timed out";
                    return VoiceExchangeOutcome::transient_failure;
                }
                if (is_transient_voice_status(result.response.status)) {
                    std::string err_text;
                    try {
                        const auto parsed = json::parse(result.response.body);
                        if (const auto* field = parsed.find("error"); field && field->is_string()) {
                            err_text = field->as_string().substr(0, 180);
                        }
                    } catch (...) {}
                    last_service_error = "Voice service busy (" + std::to_string(result.response.status) + "): " + err_text;
                    return VoiceExchangeOutcome::transient_failure;
                }
                const auto response = json::parse(result.response.body);
                const auto text = [&](const char* key) {
                    const auto* field = response.find(key);
                    return field && field->is_string() ? field->as_string() : std::string{};
                };
                const auto* generation = response.find("generation");
                if (text("schema") != "synth.voice_sample.response.v2" || text("request_id") != request_id ||
                    !generation || !generation->is_number() ||
                    generation->as_double() != static_cast<double>(generation_.generation().value()))
                    throw std::runtime_error{"Voice response ownership mismatch"};
                if (probe && result.response.status == 404) return VoiceExchangeOutcome::not_found;
                const auto* ok = response.find("ok");
                if (result.response.status != 200 || !ok || !ok->is_bool() || !ok->as_bool())
                    throw std::runtime_error{"Voice import rejected: " + text("error").substr(0, 180)};
                const auto* ready = response.find("ready");
                if (!ready || !ready->is_bool() || !ready->as_bool()) {
                    last_service_error = "Sample saved; voice backend is not ready (retry from Tools)";
                    return VoiceExchangeOutcome::transient_failure;
                }
                return VoiceExchangeOutcome::succeeded;
            },
            cancelled,
            [&](std::uint32_t delay_ms) {
                const auto wake_at = std::chrono::steady_clock::now() + std::chrono::milliseconds{delay_ms};
                std::unique_lock lock{mutex_};
                while (!cancelled() && std::chrono::steady_clock::now() < wake_at) {
                    const auto remaining = wake_at - std::chrono::steady_clock::now();
                    const auto step = std::min(remaining, std::chrono::duration_cast<std::chrono::steady_clock::duration>(
                        std::chrono::milliseconds{100}));
                    changed_.wait_for(lock, step, [&] { return cancelled(); });
                }
            });
        if (outcome == VoiceExchangeOutcome::cancelled) return false;
        if (outcome == VoiceExchangeOutcome::not_found) return false;
        if (outcome == VoiceExchangeOutcome::transient_failure) {
            throw ServiceError{last_service_error.empty() ? "Voice server unavailable or timed out" : last_service_error};
        }
        return true;
    }

    void run() noexcept {
        SampleIndex index;
        bool indexed{};
        while (!stopping_.load(std::memory_order_acquire) && !generation_.is_cancelled()) {
            Job job;
            Progress current;
            std::vector<std::string> plugins;
            std::vector<std::string> known_voice_types;
            std::uint64_t epoch{};
            {
                std::unique_lock lock{mutex_};
                changed_.wait_for(lock, std::chrono::milliseconds{250}, [&] {
                    return !jobs_.empty() || stopping_.load() || generation_.is_cancelled();
                });
                if (stopping_.load() || generation_.is_cancelled()) break;
                if (jobs_.empty()) continue;
                job = std::move(jobs_.front());
                jobs_.pop_front();
                plugins = plugins_;
                known_voice_types = known_voice_types_;
                epoch = epoch_.load(std::memory_order_acquire);
                active_ = true;
                current = progress_ = {indexed ? Phase::running : Phase::discovering, job.all};
            }
            // A late callback cannot replace a cancellation or a newly queued retry.
            const auto status = [&](std::string value) {
                std::scoped_lock lock{mutex_};
                if (epoch_.load() != epoch) return;
                progress_ = current;
                status_ = std::move(value);
            };
            auto discovery_deadline = std::chrono::steady_clock::time_point::max();
            const auto job_deadline = std::chrono::steady_clock::now() +
                (job.all ? std::chrono::minutes{14} : std::chrono::minutes{1});
            const auto cancelled = [&] {
                return stopping_.load(std::memory_order_acquire) || generation_.is_cancelled() ||
                       epoch_.load(std::memory_order_acquire) != epoch ||
                       std::chrono::steady_clock::now() >= job_deadline;
            };
            try {
                if (!indexed) {
                    status("Discovering voice samples in active game files...");
                    std::array<wchar_t, 32768> executable{};
                    const auto length = GetModuleFileNameW(nullptr, executable.data(), static_cast<DWORD>(executable.size()));
                    if (!length || length >= executable.size()) throw std::runtime_error{"Cannot resolve game Data folder"};
                    const auto until = std::chrono::steady_clock::now() + std::chrono::seconds{45};
                    const auto data = data_root_.empty() ? std::filesystem::path{executable.data()}.parent_path() / "Data" : data_root_;
                    discovery_deadline = until;
                    index.scan(data, plugins,
                               [&] { return cancelled() || std::chrono::steady_clock::now() > until; },
                               SampleIndex::read_rejected_sources(data / "F4SE/Plugins/SYNTH_rejected_voice_samples.txt"));
                    indexed = true;
                }
                current.phase = Phase::running;
                auto& complete = current.ready;
                auto& failed = current.failed;
                current.total = job.all ? index.samples().size() : (index.samples().contains(job.voice) ? 1 : 0);
                const auto total = current.total;
                const auto unavailable = compute_unavailable_voice_count(known_voice_types, index.samples());
                std::string last_failure;
                const auto voice_ids = job.all ? collect_voice_ids(index.samples()) : std::vector<std::string>{};
                const auto initial_report = (job.all && !cancelled())
                    ? post_voice_types(transport_, voice_ids, false, unavailable, cancelled)
                    : VoiceTypesReportResult{};
                std::size_t consecutive_service_failures{};
                for (const auto& [voice, sample] : index.samples()) {
                    if (!job.all && voice != job.voice) continue;
                    if (cancelled()) break;
                    const auto action = voice_sync_action(job.all, voice, initial_report);
                    if (action == VoiceSyncAction::skip_ready) {
                        ++complete;
                        continue;
                    }
                    status("Voice samples " + std::to_string(complete + failed) + "/" + std::to_string(total) + ": " + voice);
                    try {
                        if (action == VoiceSyncAction::import_direct) {
                            (void)exchange(sample, job.actor, false, cancelled);
                        } else if (!exchange(sample, job.actor, true, cancelled)) {
                            if (cancelled()) break;
                            (void)exchange(sample, job.actor, false, cancelled);
                        }
                        if (!cancelled()) {
                            ++complete;
                            consecutive_service_failures = 0;
                            std::scoped_lock lock{mutex_};
                            failure_counts_.erase(voice);
                        }
                    } catch (const ServiceError& error) {
                        ++failed;
                        ++consecutive_service_failures;
                        last_failure = voice + ": " + error.what();
                        status(last_failure);
                        if (!job.all) {
                            std::scoped_lock lock{mutex_};
                            const auto count = ++failure_counts_[voice];
                            attempted_[voice] = std::chrono::steady_clock::now() +
                                std::chrono::seconds{voice_request_failure_backoff_seconds(count)};
                            throw;
                        }
                        if (consecutive_service_failures >= voice_max_consecutive_service_failures) {
                            throw;
                        }
                    } catch (const std::exception& error) {
                        ++failed;
                        consecutive_service_failures = 0;
                        last_failure = voice + ": " + error.what();
                        status(error.what());
                        if (!job.all) throw;
                    }
                }
                if (should_finalize_voice_types(job.all, initial_report, failed, cancelled())) {
                    (void)post_voice_types(transport_, voice_ids, true, unavailable, cancelled, initial_report.style);
                }
                current.phase = failed ? Phase::failed : (complete ? Phase::complete : Phase::empty);
                if (std::chrono::steady_clock::now() >= job_deadline) current.phase = Phase::timeout;
                if (current.phase == Phase::timeout)
                    status("Voice import reached its time limit. Run Send All again to continue; saved samples are kept.");
                else if (cancelled()) status("Voice import cancelled; saved samples are kept.");
                else if (!job.all && complete == 0) status("No supported sample found for " + job.voice + ". Use TTS Studio to upload one.");
                else status("Voice samples: " + std::to_string(complete) + " ready, " + std::to_string(failed) +
                            " failed" + (unavailable ? ", " + std::to_string(unavailable) + " unavailable" : "") +
                            "; " + std::to_string(index.unsupported_archives()) + " unsupported archives. " +
                            (last_failure.empty() ? "Preview in TTS Studio." : "Last failure: " + last_failure));
            } catch (const std::exception& error) {
                const auto now = std::chrono::steady_clock::now();
                const bool discovery_timeout = !indexed && now > discovery_deadline;
                current.phase = discovery_timeout || now >= job_deadline ? Phase::timeout : Phase::failed;
                if (discovery_timeout) status("Voice discovery reached its time limit. Run Send All again to retry.");
                else status(cancelled() ? "Voice import cancelled; saved samples are kept." : error.what());
            } catch (...) {
                current.phase = Phase::failed;
                status("Voice import failed; dialogue remains available.");
            }
            std::scoped_lock lock{mutex_};
            active_ = false;
            if (epoch_.load() != epoch) {
                progress_.phase = Phase::cancelled;
                if (jobs_.empty()) status_ = "Voice import cancelled; saved samples are kept.";
            } else if (job.all) {
                bulk_queued_ = false;
            }
        }
    }

    client::WinHttpTransport transport_;
    core::CancellationToken generation_;
    std::string session_id_;
    std::filesystem::path data_root_;
    mutable std::mutex mutex_;
    std::condition_variable changed_;
    std::deque<Job> jobs_;
    std::vector<std::string> plugins_;
    std::vector<std::string> known_voice_types_;
    std::map<std::string, std::chrono::steady_clock::time_point> attempted_;
    std::map<std::string, std::uint32_t> failure_counts_;
    std::string status_{"Voices import automatically when you speak to an NPC."};
    Progress progress_{Phase::idle};
    bool active_{};
    bool bulk_queued_{};
    std::atomic_bool stopping_{};
    std::atomic_uint64_t epoch_{};
    std::uint64_t sequence_{};
    std::thread worker_; // Last: every field is initialized before the worker starts.
};

#endif // defined(_WIN32)

} // namespace synth::voice
