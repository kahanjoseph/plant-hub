import json
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from app.Deer.detect import (
    CONFIRMATION_WINDOW, END_GRACE, PERSON_HOLD_SECONDS, PERSON_REPORT_INTERVAL, Sightings, decoder_command,
    deer_confidence, gpu_decoder, save_sighting_frames,
)


HUMAN = "id;mammalia;primates;hominidae;homo;sapiens;human"
DEER = "id;mammalia;artiodactyla;cervidae;odocoileus;virginianus;white-tailed deer"
RABBIT = "id;mammalia;lagomorpha;leporidae;sylvilagus;floridanus;eastern cottontail"
BLANK = "id;;;;;;blank"


class IngestServer:
    """A local ingest endpoint that answers each request with the next scripted status (None drops the connection)."""

    def __init__(self, statuses):
        self.statuses = list(statuses)
        self.received = []
        server = self

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):
                body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
                server.received.append(body)
                status = server.statuses.pop(0)
                if status is None:
                    self.close_connection = True
                    self.wfile.flush()
                    self.connection.close()
                    return
                self.send_response(status)
                self.send_header("Content-Length", "0")
                self.end_headers()

            def log_message(self, *args):
                pass

        self.httpd = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = f"http://127.0.0.1:{self.httpd.server_address[1]}/deer/events"

    def __enter__(self):
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()
        return self

    def __exit__(self, *exc):
        self.httpd.shutdown()
        self.httpd.server_close()


class DeerDetectorTest(unittest.TestCase):
    def test_records_the_first_rule_to_confirm_a_sighting(self):
        cases = [
            (0.75, 0.75, "two_at_75"),
            (0.85, 0.76, "two_at_75"),
            (0.65, 0.85, "one_at_85_one_at_65"),
            (0.85, 0.65, "one_at_85_one_at_65"),
        ]
        for first, second, rule in cases:
            with self.subTest(first=first, second=second):
                sightings = Sightings()
                sightings.observe(10, first)
                self.assertEqual(sightings.state["pending"], [])

                sightings.observe(12, second)
                sightings.observe(13, 0.99)
                sightings.observe(13 + END_GRACE, 0)

                start, end = sightings.state["pending"]
                self.assertEqual(start["trigger_rule"], rule)
                self.assertEqual(start["confidence"], max(first, second))
                self.assertEqual(start["observed_at"], "1970-01-01T00:00:10+00:00")
                self.assertEqual(end["event_id"], start["event_id"])
                self.assertEqual(end["observed_at"], "1970-01-01T00:00:13+00:00")
                self.assertNotIn("trigger_rule", end)

    def test_logs_both_predictions_when_they_confirm_one_sighting(self):
        sightings = Sightings(camera="camera-01")
        deer = "id;mammalia;artiodactyla;cervidae;odocoileus;virginianus;white-tailed deer"
        person = "id;mammalia;primates;hominidae;homo;sapiens;human"
        first = {"detections": [{"raw_classifications": {"classes": [deer, person], "scores": [0.66, 0.25]}}]}
        second = {"detections": [{"raw_classifications": {"classes": [deer], "scores": [0.91]}}]}

        with self.assertLogs("app.Deer.detect", level="INFO") as logs:
            sightings.observe(10, deer_confidence(first), first)
            sightings.observe(11, deer_confidence(second), second)
            sightings.observe(12, 0.98)

        message, = logs.records
        record = json.loads(message.getMessage())
        self.assertEqual(record["event"], "deer_sighting_triggered")
        self.assertEqual(record["event_id"], sightings.state["pending"][0]["event_id"])
        self.assertEqual(record["camera"], "camera-01")
        self.assertEqual(record["trigger_rule"], "one_at_85_one_at_65")
        self.assertEqual(record["frames"], [
            {
                "observed_at": "1970-01-01T00:00:10+00:00",
                "deer_confidence": 0.66,
                "classifications": [{"label": deer, "score": 0.66}, {"label": person, "score": 0.25}],
            },
            {
                "observed_at": "1970-01-01T00:00:11+00:00",
                "deer_confidence": 0.91,
                "classifications": [{"label": deer, "score": 0.91}],
            },
        ])

    def test_blocks_and_logs_a_deer_candidate_after_two_human_classifications(self):
        sightings = Sightings(camera="camera-01")
        sightings.observe(0, 0, self.human_prediction(0.7589))
        sightings.observe(0.5, 0, self.human_prediction(0.5025))
        sightings.observe(1, 0, self.human_prediction(0.6811))

        with self.assertLogs("app.Deer.detect", level="INFO") as logs:
            sightings.observe(3.5, 0.7887)
            sightings.observe(4, 0.797)

        self.assertIsNone(sightings.state["active"])
        self.assertEqual(self.kinds(sightings), ["person"])
        message, = logs.records
        record = json.loads(message.getMessage())
        self.assertEqual(record["event"], "deer_sighting_blocked_person")
        self.assertEqual(record["camera"], "camera-01")
        self.assertEqual([frame["classifications"][0]["score"] for frame in record["person_frames"]], [0.7589, 0.6811])

    def test_saves_a_deer_after_an_isolated_human_classification(self):
        sightings = Sightings()
        sightings.observe(0, 0, self.human_prediction(0.9))
        sightings.observe(CONFIRMATION_WINDOW + 0.5, 0, self.human_prediction(0.9))

        sightings.observe(5, 0.699)
        sightings.observe(5.5, 0.951)

        event, = sightings.state["pending"]
        self.assertEqual(event["observed_at"], "1970-01-01T00:00:05+00:00")

    def test_releases_the_person_hold_after_its_window_or_a_stream_disconnect(self):
        for disconnect in (False, True):
            with self.subTest(disconnect=disconnect):
                sightings = Sightings()
                sightings.observe(0, 0, self.human_prediction(0.9))
                sightings.observe(1, 0, self.human_prediction(0.9))
                if disconnect:
                    sightings.interrupt(2)
                later = 2 if disconnect else 1 + PERSON_HOLD_SECONDS + 0.5

                sightings.observe(later, 0.8)
                sightings.observe(later + 0.5, 0.8)

                self.assertEqual(self.kinds(sightings), ["person", "deer"])

    def test_reports_a_confirmed_person_once_per_interval(self):
        sightings = Sightings()
        sightings.observe(0, 0, self.human_prediction(0.9))
        sightings.observe(5, 0, self.human_prediction(0.9))
        self.assertEqual(sightings.state["pending"], [])

        sightings.observe(5.5, 0, self.human_prediction(0.9))
        sightings.observe(6, 0, self.human_prediction(0.9))
        sightings.observe(5.5 + PERSON_REPORT_INTERVAL, 0, self.human_prediction(0.9))
        sightings.observe(6 + PERSON_REPORT_INTERVAL, 0, self.human_prediction(0.9))

        reports = [event for event in sightings.state["pending"] if event["type"] == "person"]
        self.assertEqual([event["type"] for event in reports], ["person", "person"])
        self.assertEqual(reports[0]["observed_at"], "1970-01-01T00:00:05.500000+00:00")
        self.assertEqual(reports[1]["observed_at"], "1970-01-01T00:00:36+00:00")
        self.assertNotEqual(reports[0]["event_id"], reports[1]["event_id"])

    def kinds(self, sightings):
        return [event["kind"] for event in sightings.state["pending"] if event["type"] == "start"]

    def human_prediction(self, confidence):
        return {"detections": [{"raw_classifications": {"classes": ["human"], "scores": [confidence]}}]}

    def test_requires_two_consecutive_deer_scores_within_the_window_below_ninety(self):
        cases = [
            [(10, 0.89), (11, 0)],
            [(10, 0.74), (11, 0.84)],
            [(10, 0.89), (11, 0), (12, 0.67)],
            [(10, 0.89), (10 + CONFIRMATION_WINDOW + 0.1, 0.67)],
        ]
        for frames in cases:
            with self.subTest(frames=frames):
                sightings = Sightings()
                for observed, confidence in frames:
                    sightings.observe(observed, confidence)
                self.assertEqual(sightings.state["pending"], [])

    def test_pairs_frames_from_a_slow_classifier_up_to_four_seconds_apart(self):
        sightings = Sightings()
        sightings.observe(10, 0.80)
        sightings.observe(14, 0.78)

        start, = sightings.state["pending"]
        self.assertEqual(start["trigger_rule"], "two_at_75")
        self.assertEqual(start["observed_at"], "1970-01-01T00:00:10+00:00")

    def test_starts_a_sighting_from_one_frame_at_ninety(self):
        sightings = Sightings()
        sightings.observe(10, 0.90)

        start, = sightings.state["pending"]
        self.assertEqual(start["type"], "start")
        self.assertEqual(start["trigger_rule"], "one_at_90")
        self.assertEqual(start["confidence"], 0.90)
        self.assertEqual(start["observed_at"], "1970-01-01T00:00:10+00:00")

    def test_keeps_a_two_frame_rule_when_the_second_frame_is_also_at_ninety(self):
        sightings = Sightings()
        sightings.observe(10, 0.80)
        sightings.observe(11, 0.95)

        start, = sightings.state["pending"]
        self.assertEqual(start["trigger_rule"], "two_at_75")
        self.assertEqual(start["observed_at"], "1970-01-01T00:00:10+00:00")

    def test_blocks_a_one_frame_sighting_during_the_person_hold(self):
        sightings = Sightings()
        sightings.observe(0, 0, self.human_prediction(0.9))
        sightings.observe(1, 0, self.human_prediction(0.9))

        with self.assertLogs("app.Deer.detect", level="INFO"):
            sightings.observe(2, 0.97)

        self.assertIsNone(sightings.state["active"])
        self.assertEqual(self.kinds(sightings), ["person"])

    def test_discards_partial_confirmation_on_disconnect(self):
        sightings = Sightings()
        sightings.observe(10, 0.89)
        sightings.finish()
        sightings.observe(12, 0.65)

        self.assertEqual(sightings.state["pending"], [])

    def test_groups_deer_that_reappear_during_the_same_visit(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(11, 0.9)
        sightings.observe(17, 0)
        sightings.observe(42, 0.85)
        sightings.observe(55, 0)
        sightings.observe(91, 0.8)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start"])

        sightings.observe(91 + END_GRACE, 0)

        start, end = sightings.state["pending"]
        self.assertEqual(end["event_id"], start["event_id"])
        self.assertEqual(end["observed_at"], "1970-01-01T00:01:31+00:00")

    def test_confident_frame_after_a_quiet_minute_starts_a_new_visit(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(11, 0.9)
        sightings.observe(71, 0.8)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start", "end"])

        sightings.observe(72, 0.8)

        first, end, second = sightings.state["pending"]
        self.assertEqual(end["event_id"], first["event_id"])
        self.assertNotEqual(second["event_id"], first["event_id"])
        self.assertEqual(second["observed_at"], "1970-01-01T00:01:11+00:00")

    def test_reports_the_frames_that_triggered_a_sighting_and_saves_their_images(self):
        deer = "id;mammalia;artiodactyla;cervidae;odocoileus;virginianus;white-tailed deer"
        cases = [([(10, 0.95)], [0.95]), ([(10, 0.8), (11, 0.7), (12, 0.86)], [0.7, 0.86])]
        for observations, expected in cases:
            with self.subTest(observations=observations), tempfile.TemporaryDirectory() as directory:
                sightings = Sightings()
                for observed, confidence in observations:
                    prediction = {"detections": [{"raw_classifications": {"classes": [deer], "scores": [confidence]}}]}
                    confirmed = sightings.observe(observed, confidence, prediction, str(confidence).encode())

                event_id, frames = confirmed
                save_sighting_frames(directory, event_id, frames, lambda pixels, path: path.write_bytes(pixels))

                start = json.loads(json.dumps(sightings.state["pending"][0]))
                self.assertEqual(start["event_id"], event_id)
                self.assertEqual([frame["deer_confidence"] for frame in start["frames"]], expected)
                self.assertEqual(start["frames"][0]["classifications"], [{"label": deer, "score": expected[0]}])
                for position, confidence in enumerate(expected, start=1):
                    image = Path(directory) / event_id / f"{position}.jpg"
                    self.assertEqual(image.read_bytes(), str(confidence).encode())

    def test_a_full_disk_does_not_stop_detection(self):
        def write_image(pixels, path):
            raise OSError("No space left on device")

        sightings = Sightings()
        with tempfile.TemporaryDirectory() as directory:
            save_sighting_frames(directory, *sightings.observe(10, 0.95), write_image)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start"])

    def test_unclassified_frames_do_not_break_a_pending_confirmation(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(10.5, None)
        sightings.observe(11, 0.8)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start"])
        self.assertIsNone(deer_confidence({"detections": []}))

    def test_stream_interruption_keeps_the_visit_open_within_the_grace_period(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(11, 0.9)
        sightings.interrupt(15)
        sightings.observe(20, 0.9)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start"])

        sightings.interrupt(20 + END_GRACE)

        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start", "end"])

    def test_corrupt_state_file_is_set_aside(self):
        with tempfile.TemporaryDirectory() as directory:
            state_file = Path(directory) / "state.json"
            state_file.write_text("{not json")

            sightings = Sightings(state_file)

            self.assertEqual(sightings.state, {"active": None, "pending": []})
            self.assertTrue(state_file.with_suffix(".corrupt").exists())

    def test_delivery_drops_rejected_events_and_accepts_any_success(self):
        sightings = self.confirmed_and_ended_sighting()

        with IngestServer([422, 200]) as server:
            self.assertTrue(sightings.deliver(server.url, "token", "camera-01"))

        self.assertEqual([body["type"] for body in server.received], ["start", "end"])
        self.assertEqual(sightings.state["pending"], [])

    def test_delivery_keeps_events_queued_on_server_and_connection_failures(self):
        for statuses in ([500], [403], [None]):
            with self.subTest(statuses=statuses):
                sightings = self.confirmed_and_ended_sighting()

                with IngestServer(statuses) as server:
                    self.assertFalse(sightings.deliver(server.url, "token", "camera-01"))

                self.assertEqual([event["type"] for event in sightings.state["pending"]], ["start", "end"])

    def visits(self, frames):
        """Feed (second, label, score) frames and return the queued start and end events."""
        sightings = Sightings()
        for observed, label, score in frames:
            prediction = {"detections": [{"raw_classifications": {"classes": [label], "scores": [score]}}]}
            sightings.observe(observed, deer_confidence(prediction), prediction)
        return [event for event in sightings.state["pending"] if event["type"] != "person"]

    def test_records_a_visit_by_a_person_or_another_animal_from_two_frames(self):
        for label, kind in ((HUMAN, "person"), (RABBIT, "animal")):
            with self.subTest(kind=kind):
                self.assertEqual(self.visits([(10, label, 0.9), (20, label, 0.9), (30, label, 0.6)]), [])

                start, end = self.visits([(10, label, 0.7), (12, label, 0.9), (40, label, 0.9), (41, BLANK, 0.9), (100, BLANK, 0.9)])

                self.assertEqual((start["type"], start["kind"], start["confidence"]), ("start", kind, 0.9))
                self.assertEqual(start["observed_at"], "1970-01-01T00:00:10+00:00")
                self.assertEqual(len(start["frames"]), 2)
                self.assertEqual((end["type"], end["event_id"]), ("end", start["event_id"]))
                self.assertEqual(end["observed_at"], "1970-01-01T00:00:40+00:00")

    def test_an_animal_that_turns_out_to_be_a_deer_or_person_stays_one_event(self):
        for label, kind in ((DEER, "deer"), (HUMAN, "person")):
            with self.subTest(kind=kind):
                animal, changed, end = self.visits([
                    (10, RABBIT, 0.9), (11, RABBIT, 0.9), (30, label, 0.8), (31, label, 0.8), (32, RABBIT, 0.9),
                    (33, RABBIT, 0.9), (31 + END_GRACE, BLANK, 0.9),
                ])

                self.assertEqual([animal["type"], changed["type"], end["type"]], ["start", "start", "end"])
                self.assertEqual((animal["kind"], changed["kind"]), ("animal", kind))
                self.assertEqual({animal["event_id"]}, {changed["event_id"], end["event_id"]})
                self.assertEqual(changed["observed_at"], "1970-01-01T00:00:30+00:00")

    def test_a_deer_after_a_finished_animal_visit_is_a_new_event(self):
        animal, end, deer = self.visits([(10, RABBIT, 0.9), (11, RABBIT, 0.9), (11 + END_GRACE, DEER, 0.95)])

        self.assertEqual((end["type"], end["event_id"]), ("end", animal["event_id"]))
        self.assertEqual(deer["kind"], "deer")
        self.assertNotEqual(deer["event_id"], animal["event_id"])

    def test_a_person_during_a_deer_visit_gets_their_own_event(self):
        deer, person = self.visits([
            (10, DEER, 0.95), (11, RABBIT, 0.9), (12, RABBIT, 0.9), (13, HUMAN, 0.9), (14, HUMAN, 0.9),
        ])

        self.assertEqual((deer["kind"], person["kind"]), ("deer", "person"))
        self.assertNotEqual(deer["event_id"], person["event_id"])

    def test_stream_interruption_ends_a_person_visit_only_after_the_grace_period(self):
        sightings = Sightings()
        sightings.observe(10, 0, self.human_prediction(0.9))
        sightings.observe(11, 0, self.human_prediction(0.9))
        sightings.interrupt(15)
        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["person", "start"])

        sightings.interrupt(11 + END_GRACE)
        self.assertEqual([event["type"] for event in sightings.state["pending"]], ["person", "start", "end"])

    def confirmed_and_ended_sighting(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(11, 0.9)
        sightings.finish()
        return sightings

    def test_decodes_on_the_gpu_only_when_ffmpeg_can_open_it(self):
        self.assertIsNone(gpu_decoder("ffmpeg-that-does-not-exist"))

        software = decoder_command("rtsp://camera", False, "ffmpeg")
        self.assertNotIn("-hwaccel", software)

        gpu = decoder_command("rtsp://camera", False, "ffmpeg", "/dev/dri/renderD128")
        hwaccel = gpu.index("-hwaccel")
        self.assertEqual(gpu[hwaccel:hwaccel + 4], ["-hwaccel", "vaapi", "-hwaccel_device", "/dev/dri/renderD128"])
        self.assertLess(hwaccel, gpu.index("-i"))
