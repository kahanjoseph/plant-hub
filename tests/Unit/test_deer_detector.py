import json
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from app.Deer.detect import END_GRACE, Sightings, deer_confidence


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

    def test_requires_two_consecutive_deer_scores_within_two_seconds(self):
        cases = [
            [(10, 0.99), (11, 0)],
            [(10, 0.74), (11, 0.84)],
            [(10, 0.99), (11, 0), (12, 0.67)],
            [(10, 0.99), (12.1, 0.67)],
        ]
        for frames in cases:
            with self.subTest(frames=frames):
                sightings = Sightings()
                for observed, confidence in frames:
                    sightings.observe(observed, confidence)
                self.assertEqual(sightings.state["pending"], [])

    def test_discards_partial_confirmation_on_disconnect(self):
        sightings = Sightings()
        sightings.observe(10, 0.95)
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

    def confirmed_and_ended_sighting(self):
        sightings = Sightings()
        sightings.observe(10, 0.9)
        sightings.observe(11, 0.9)
        sightings.finish()
        return sightings
