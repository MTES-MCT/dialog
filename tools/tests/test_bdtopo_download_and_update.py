"""Tests de tools/bdtopo_download_and_update.

Lancement : make test_tools (ou python3 -m unittest discover -s tools/tests -v)

Le réseau (Géoplateforme), 7z et l'AWS CLI sont simulés : aucun accès externe.
"""
import argparse
import importlib.machinery
import importlib.util
import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest import mock

import requests

SCRIPT_PATH = Path(__file__).resolve().parents[1] / "bdtopo_download_and_update"


def _load_script():
    # Le script n'a pas d'extension .py : on le charge explicitement.
    loader = importlib.machinery.SourceFileLoader("bdtopo_download_and_update", str(SCRIPT_PATH))
    spec = importlib.util.spec_from_loader(loader.name, loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


bdtopo = _load_script()

RESOURCE_URL = bdtopo.BDTOPO_RESOURCE_URL
DOWNLOAD_URL = "https://data.geopf.fr/telechargement/download/BDTOPO_EXPRESS"
FXX = "BDTOPO-EXPRESS_3-5__GPKG_LAMB93_FXX"
MTQ = "BDTOPO-EXPRESS_3-5__GPKG_RGAF09UTM20_MTQ"
SPM = "BDTOPO-EXPRESS_3-5__GPKG_RGSPM06U21_SPM"


# --- Flux Atom simulés --------------------------------------------------------


def _feed(entries: list[str], page: int = 1, page_count: int = 1) -> bytes:
    return f"""<?xml version='1.0' encoding='UTF-8'?>
<feed xmlns="http://www.w3.org/2005/Atom"
      xmlns:gpf_dl="https://data.geopf.fr/annexes/ressources/xsd/gpf_dl.xsd"
      gpf_dl:page="{page}" gpf_dl:pagecount="{page_count}">
  <title>BD TOPO EXPRESS</title>
  {''.join(entries)}
</feed>""".encode()


def _dataset_entry(zone: str, prefix: str, date: str = "2026-11-29", fmt: str = "GPKG") -> str:
    return f"""<entry>
    <title>{prefix}_LATEST</title>
    <link href="{RESOURCE_URL}/{prefix}_LATEST" rel="alternate" type="application/atom+xml"/>
    <content>{prefix}_{date}</content>
    <gpf_dl:zone term="{zone}" label="{zone}"/>
    <gpf_dl:format term="{fmt}" label="{fmt}"/>
    <gpf_dl:editionDate>{date}</gpf_dl:editionDate>
  </entry>"""


def _file_entry(prefix: str, filename: str) -> str:
    return f"""<entry>
    <link href="{DOWNLOAD_URL}/{prefix}_LATEST/{filename}" rel="section"
          type="application/x-7z-compressed"/>
  </entry>"""


def _files_feed(prefix: str, filenames: list[str]) -> bytes:
    return _feed([_file_entry(prefix, name) for name in filenames])


class FakeResponse:
    def __init__(self, status_code=200, content=b"", headers=None, chunks=None, fail_after=False):
        self.status_code = status_code
        self.content = content
        self.headers = headers or {}
        self._chunks = chunks if chunks is not None else [content]
        self._fail_after = fail_after

    def raise_for_status(self):
        if self.status_code >= 400:
            raise requests.exceptions.HTTPError(f"{self.status_code} Error")

    def iter_content(self, chunk_size=None):
        yield from self._chunks
        if self._fail_after:
            raise requests.exceptions.ChunkedEncodingError("connexion interrompue")


class FakeGeopf:
    """Simule l'API de la Géoplateforme : URL (ou (URL, page)) -> réponses successives
    (la dernière est répétée)."""

    def __init__(self, routes: dict):
        self.routes = {key: list(value) if isinstance(value, list) else [value] for key, value in routes.items()}
        self.calls = []

    def __call__(self, url, params=None, **kwargs):
        page = (params or {}).get("page", 1)
        self.calls.append((url, page))
        responses = self.routes.get((url, page)) or self.routes[url]
        content = responses.pop(0) if len(responses) > 1 else responses[0]
        return FakeResponse(content=content)


def _no_wait():
    """Neutralise les attentes (limite de débit, backoff) pendant les tests."""
    return mock.patch.object(bdtopo.time, "sleep")


# --- Découverte des archives --------------------------------------------------


class GetBdtopoArchivesTest(unittest.TestCase):
    def _catalog(self, overrides: dict | None = None):
        routes = {
            RESOURCE_URL: _feed(
                [
                    _dataset_entry("MTQ", MTQ),
                    _dataset_entry("SPM", SPM),
                    _dataset_entry("FXX", FXX),
                ]
            ),
            # Volumes listés dans le désordre, comme le fait réellement le flux.
            f"{RESOURCE_URL}/{FXX}_LATEST": _files_feed(
                FXX, [f"{FXX}_2026-11-29.7z.{n:03d}" for n in (3, 1, 2)]
            ),
            f"{RESOURCE_URL}/{MTQ}_LATEST": _files_feed(MTQ, [f"{MTQ}_2026-11-29.7z"]),
            f"{RESOURCE_URL}/{SPM}_LATEST": _files_feed(SPM, [f"{SPM}_2026-11-29.7z"]),
        }
        routes.update(overrides or {})
        return FakeGeopf(routes)

    def _run(self, fake, zones):
        with mock.patch.object(bdtopo, "_geopf_request", side_effect=fake):
            return bdtopo._get_bdtopo_archives(zones)

    def test_lists_requested_zones_with_ordered_parts_metropole_first(self):
        archives = self._run(self._catalog(), ["FXX", "MTQ"])

        self.assertEqual(["FXX", "MTQ"], [a["zone"] for a in archives])
        self.assertEqual(f"{FXX}_2026-11-29.7z", archives[0]["name"])
        self.assertEqual(
            [f"{DOWNLOAD_URL}/{FXX}_LATEST/{FXX}_2026-11-29.7z.{n:03d}" for n in (1, 2, 3)],
            archives[0]["urls"],
        )
        self.assertEqual([f"{DOWNLOAD_URL}/{MTQ}_LATEST/{MTQ}_2026-11-29.7z"], archives[1]["urls"])

    def test_does_not_fetch_files_of_unrequested_zones(self):
        fake = self._catalog()
        self._run(fake, ["MTQ"])

        self.assertNotIn((f"{RESOURCE_URL}/{FXX}_LATEST", 1), fake.calls)
        self.assertNotIn((f"{RESOURCE_URL}/{SPM}_LATEST", 1), fake.calls)

    def test_ignores_non_gpkg_datasets(self):
        fake = self._catalog(
            {
                RESOURCE_URL: _feed(
                    [_dataset_entry("MTQ", MTQ + "_SHP", fmt="SHP"), _dataset_entry("MTQ", MTQ)]
                )
            }
        )
        archives = self._run(fake, ["MTQ"])

        self.assertEqual([f"{MTQ}_2026-11-29.7z"], [a["name"] for a in archives])

    def test_exits_when_a_requested_zone_is_missing_from_the_catalog(self):
        with mock.patch("sys.stderr"), self.assertRaises(SystemExit):
            self._run(self._catalog(), ["MTQ", "GUF"])

    def test_follows_catalog_pagination(self):
        fake = self._catalog(
            {
                (RESOURCE_URL, 1): _feed([_dataset_entry("FXX", FXX)], page=1, page_count=2),
                (RESOURCE_URL, 2): _feed([_dataset_entry("MTQ", MTQ)], page=2, page_count=2),
            }
        )
        archives = self._run(fake, ["FXX", "MTQ"])

        self.assertEqual(["FXX", "MTQ"], [a["zone"] for a in archives])

    def test_refetches_files_feed_served_by_a_stale_node(self):
        # 1er appel : un nœud désynchronisé liste encore l'édition précédente.
        fake = self._catalog(
            {
                f"{RESOURCE_URL}/{MTQ}_LATEST": [
                    _files_feed(MTQ, [f"{MTQ}_2026-11-22.7z"]),
                    _files_feed(MTQ, [f"{MTQ}_2026-11-29.7z"]),
                ]
            }
        )
        archives = self._run(fake, ["MTQ"])

        self.assertEqual(f"{MTQ}_2026-11-29.7z", archives[0]["name"])
        self.assertEqual([f"{DOWNLOAD_URL}/{MTQ}_LATEST/{MTQ}_2026-11-29.7z"], archives[0]["urls"])
        self.assertEqual(2, fake.calls.count((f"{RESOURCE_URL}/{MTQ}_LATEST", 1)))

    def test_falls_back_to_latest_listed_edition_when_expected_one_never_appears(self):
        fake = self._catalog(
            {
                f"{RESOURCE_URL}/{MTQ}_LATEST": _files_feed(
                    MTQ, [f"{MTQ}_2026-11-15.7z", f"{MTQ}_2026-11-22.7z"]
                )
            }
        )
        with mock.patch("sys.stderr"):
            archives = self._run(fake, ["MTQ"])

        self.assertEqual(f"{MTQ}_2026-11-22.7z", archives[0]["name"])
        self.assertEqual([f"{DOWNLOAD_URL}/{MTQ}_LATEST/{MTQ}_2026-11-22.7z"], archives[0]["urls"])


class ArchivesFromUrlsTest(unittest.TestCase):
    def test_groups_manual_urls_by_archive_and_orders_parts(self):
        archives = bdtopo._archives_from_urls(
            [
                f"https://x/{MTQ}_2026-11-29.7z",
                f"https://x/{FXX}_2026-11-29.7z.002",
                f"https://x/{FXX}_2026-11-29.7z.001",
            ]
        )

        self.assertEqual(
            [
                {
                    "zone": "FXX",
                    "name": f"{FXX}_2026-11-29.7z",
                    "urls": [f"https://x/{FXX}_2026-11-29.7z.001", f"https://x/{FXX}_2026-11-29.7z.002"],
                },
                {"zone": "MTQ", "name": f"{MTQ}_2026-11-29.7z", "urls": [f"https://x/{MTQ}_2026-11-29.7z"]},
            ],
            archives,
        )


class LocalArchivesTest(unittest.TestCase):
    def test_groups_local_files_and_prefers_volumes_over_merged_archive(self):
        with tempfile.TemporaryDirectory() as tmp:
            archives_dir = Path(tmp)
            for name in [
                f"{FXX}_2026-11-29.7z",  # archive fusionnée par --local-archive
                f"{FXX}_2026-11-29.7z.002",
                f"{FXX}_2026-11-29.7z.001",
                f"{MTQ}_2026-11-29.7z",
                "bdtopo_manifest.json",
            ]:
                (archives_dir / name).touch()

            archives = bdtopo._local_archives(archives_dir)

            self.assertEqual(["FXX", "MTQ"], [a["zone"] for a in archives])
            self.assertEqual(
                [f"{FXX}_2026-11-29.7z.001", f"{FXX}_2026-11-29.7z.002"],
                [p.name for p in archives[0]["parts"]],
            )
            self.assertEqual([f"{MTQ}_2026-11-29.7z"], [p.name for p in archives[1]["parts"]])


# --- HTTP : limite de débit, retries, reprise --------------------------------


class GeopfRequestTest(unittest.TestCase):
    def setUp(self):
        bdtopo._geopf_last_request_at = 0.0

    def test_retries_transient_404_then_succeeds(self):
        responses = [FakeResponse(404), FakeResponse(200, b"ok")]
        with _no_wait(), mock.patch.object(bdtopo.requests, "get", side_effect=responses) as get:
            response = bdtopo._geopf_request("https://geopf/x")

        self.assertEqual(b"ok", response.content)
        self.assertEqual(2, get.call_count)

    def test_raises_after_max_attempts(self):
        with _no_wait(), mock.patch.object(bdtopo.requests, "get", return_value=FakeResponse(404)) as get:
            with self.assertRaises(requests.exceptions.HTTPError):
                bdtopo._geopf_request("https://geopf/x", max_attempts=3)

        self.assertEqual(3, get.call_count)

    def test_spaces_consecutive_requests_to_respect_rate_limit(self):
        clock = iter([100.0, 100.0, 100.2, 100.2])
        with mock.patch.object(bdtopo.time, "monotonic", side_effect=lambda: next(clock)), mock.patch.object(
            bdtopo.time, "sleep"
        ) as sleep, mock.patch.object(bdtopo.requests, "get", return_value=FakeResponse(200)):
            bdtopo._geopf_request("https://geopf/a")
            bdtopo._geopf_request("https://geopf/b")

        sleep.assert_called_once()
        self.assertAlmostEqual(bdtopo._GEOPF_MIN_INTERVAL - 0.2, sleep.call_args.args[0])


class DownloadFileTest(unittest.TestCase):
    def test_resumes_interrupted_download_with_range_request(self):
        responses = [
            FakeResponse(200, headers={"content-length": "6"}, chunks=[b"abc"], fail_after=True),
            FakeResponse(206, headers={"content-range": "bytes 3-5/6"}, chunks=[b"def"]),
        ]
        with tempfile.TemporaryDirectory() as tmp, _no_wait(), mock.patch.object(
            bdtopo, "_geopf_request", side_effect=responses
        ) as request:
            dest = Path(tmp) / "archive.7z"
            bdtopo._download_file("https://geopf/archive.7z", dest)

            self.assertEqual(b"abcdef", dest.read_bytes())
        self.assertEqual({}, request.call_args_list[0].kwargs["headers"])
        self.assertEqual({"Range": "bytes=3-"}, request.call_args_list[1].kwargs["headers"])

    def test_restarts_from_scratch_when_server_ignores_range(self):
        responses = [
            FakeResponse(200, headers={"content-length": "6"}, chunks=[b"abc"], fail_after=True),
            FakeResponse(200, headers={"content-length": "6"}, chunks=[b"abcdef"]),
        ]
        with tempfile.TemporaryDirectory() as tmp, _no_wait(), mock.patch.object(
            bdtopo, "_geopf_request", side_effect=responses
        ):
            dest = Path(tmp) / "archive.7z"
            bdtopo._download_file("https://geopf/archive.7z", dest)

            self.assertEqual(b"abcdef", dest.read_bytes())

    def test_retries_truncated_download(self):
        responses = [
            FakeResponse(200, headers={"content-length": "6"}, chunks=[b"abc"]),
            FakeResponse(206, headers={"content-range": "bytes 3-5/6"}, chunks=[b"def"]),
        ]
        with tempfile.TemporaryDirectory() as tmp, _no_wait(), mock.patch.object(
            bdtopo, "_geopf_request", side_effect=responses
        ):
            dest = Path(tmp) / "archive.7z"
            bdtopo._download_file("https://geopf/archive.7z", dest)

            self.assertEqual(b"abcdef", dest.read_bytes())

    def test_overwrites_a_previous_file(self):
        response = FakeResponse(200, headers={"content-length": "3"}, chunks=[b"new"])
        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(bdtopo, "_geopf_request", return_value=response):
            dest = Path(tmp) / "archive.7z"
            dest.write_bytes(b"old content")
            bdtopo._download_file("https://geopf/archive.7z", dest)

            self.assertEqual(b"new", dest.read_bytes())

    def test_gives_up_after_max_attempts(self):
        with tempfile.TemporaryDirectory() as tmp, _no_wait(), mock.patch.object(
            bdtopo, "_geopf_request", side_effect=requests.exceptions.HTTPError("404")
        ) as request:
            with self.assertRaises(requests.exceptions.HTTPError):
                bdtopo._download_file("https://geopf/archive.7z", Path(tmp) / "a.7z", max_attempts=2)

        self.assertEqual(2, request.call_count)


# --- Contenu des archives et manifest ----------------------------------------


def _slt_listing(paths: list[str]) -> str:
    blocks = [f"Path = {path}\nSize = 1234\nAttributes = A\n" for path in paths]
    return "--\nPath = archive.7z\nType = 7z\n\n----------\n" + "\n".join(blocks) + "\n"


class ListArchiveGpkgsTest(unittest.TestCase):
    ROOT = (
        f"{MTQ}_2026-11-29/BDTOPO-EXPRESS/1_DONNEES_LIVRAISON_2026-11-00160/"
        "BDT_3-5_EXPRESS_GPKG_RGAF09UTM20_MTQ_ED2026-11-29"
    )

    def _list(self, paths, tables):
        result = subprocess.CompletedProcess([], 0, stdout=_slt_listing(paths), stderr="")
        with mock.patch.object(bdtopo, "_check_command_exists", return_value=True), mock.patch.object(
            bdtopo.subprocess, "run", return_value=result
        ):
            return bdtopo._list_archive_gpkgs(Path("archive.7z"), tables, "MTQ")

    def test_keeps_target_tables_of_transport_and_adresses_themes(self):
        entries = self._list(
            [
                f"{self.ROOT}/TRANSPORT/troncon_de_route.gpkg",
                f"{self.ROOT}/ADRESSES/voie_nommee.gpkg",
                f"{self.ROOT}/TRANSPORT/aerodrome.gpkg",
                f"{self.ROOT}/BATI/troncon_de_route.gpkg",
                f"{self.ROOT}/TRANSPORT",
            ],
            ["troncon_de_route", "voie_nommee"],
        )

        self.assertEqual(
            [
                {
                    "zone": "MTQ",
                    "table": "troncon_de_route",
                    "path": f"{self.ROOT}/TRANSPORT/troncon_de_route.gpkg",
                    "size": 1234,
                },
                {
                    "zone": "MTQ",
                    "table": "voie_nommee",
                    "path": f"{self.ROOT}/ADRESSES/voie_nommee.gpkg",
                    "size": 1234,
                },
            ],
            entries,
        )

    def test_normalizes_windows_separators(self):
        windows_path = f"{self.ROOT}/TRANSPORT/troncon_de_route.gpkg".replace("/", "\\")
        entries = self._list([windows_path], ["troncon_de_route"])

        self.assertEqual(f"{self.ROOT}/TRANSPORT/troncon_de_route.gpkg", entries[0]["path"])


class ManifestTest(unittest.TestCase):
    MANIFEST = {
        "entries": [
            {"zone": "FXX", "table": "troncon_de_route", "path": "fxx/troncon_de_route.gpkg"},
            {"zone": "FXX", "table": "voie_nommee", "path": "fxx/voie_nommee.gpkg"},
            {"zone": "MTQ", "table": "troncon_de_route", "path": "mtq/troncon_de_route.gpkg"},
        ]
    }

    def test_selects_every_territory_of_the_requested_table(self):
        selected = bdtopo._select_manifest_entries(self.MANIFEST, ["troncon_de_route"])

        self.assertEqual(["FXX", "MTQ"], [entry["zone"] for entry in selected])

    def test_selects_all_entries_without_table_filter(self):
        self.assertEqual(self.MANIFEST["entries"], bdtopo._select_manifest_entries(self.MANIFEST, None))

    def test_rejects_unknown_table(self):
        with mock.patch("sys.stderr"):
            self.assertIsNone(bdtopo._select_manifest_entries(self.MANIFEST, ["inconnue"]))

    def test_extracts_millesime_from_edition_in_paths(self):
        self.assertEqual(
            "2026-11-29",
            bdtopo._extract_millesime_from_paths([f"{ListArchiveGpkgsTest.ROOT}/TRANSPORT/troncon_de_route.gpkg"]),
        )


class S3TransfersTest(unittest.TestCase):
    S3 = bdtopo.S3Config(bucket="bucket", endpoint="oos.example", region="eu", prefix="bdtopo")

    def test_uploads_each_territory_under_its_own_key(self):
        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(bdtopo, "_s3_cp", return_value=0) as s3_cp:
            extracted = Path(tmp)
            entries = []
            for zone in ("FXX", "MTQ"):
                path = extracted / zone / "troncon_de_route.gpkg"
                path.parent.mkdir()
                path.write_bytes(b"xyz")
                entries.append({"zone": zone, "table": "troncon_de_route", "path": f"{zone}/troncon_de_route.gpkg"})

            self.assertEqual(0, bdtopo._upload_gpkgs_to_s3(entries, extracted, self.S3))

        self.assertEqual(
            ["s3://bucket/bdtopo/FXX/troncon_de_route.gpkg", "s3://bucket/bdtopo/MTQ/troncon_de_route.gpkg"],
            [c.args[1] for c in s3_cp.call_args_list],
        )
        self.assertEqual(
            ["bdtopo/FXX/troncon_de_route.gpkg", "bdtopo/MTQ/troncon_de_route.gpkg"],
            [e["key"] for e in entries],
        )
        self.assertEqual([3, 3], [e["size"] for e in entries])

    def test_download_skips_present_files_and_falls_back_to_zone_key(self):
        def fake_cp(source, destination, s3):
            Path(destination).write_bytes(b"abc")
            return 0

        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(bdtopo, "_s3_cp", side_effect=fake_cp) as s3_cp:
            extracted = Path(tmp)
            (extracted / "fxx.gpkg").write_bytes(b"abc")
            entries = [
                {"zone": "FXX", "table": "voie_nommee", "path": "fxx.gpkg", "size": 3},
                {"zone": "MTQ", "table": "voie_nommee", "path": "mtq/voie_nommee.gpkg", "size": 3},
            ]

            self.assertEqual(0, bdtopo._download_gpkgs_from_s3(entries, extracted, self.S3))

        s3_cp.assert_called_once()
        self.assertEqual("s3://bucket/bdtopo/MTQ/voie_nommee.gpkg", s3_cp.call_args.args[0])

    def test_download_fails_on_unexpected_size(self):
        def fake_cp(source, destination, s3):
            Path(destination).write_bytes(b"truncated")
            return 0

        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(
            bdtopo, "_s3_cp", side_effect=fake_cp
        ), mock.patch("sys.stderr"):
            entries = [{"zone": "MTQ", "table": "voie_nommee", "path": "mtq.gpkg", "size": 3}]
            self.assertEqual(1, bdtopo._download_gpkgs_from_s3(entries, Path(tmp), self.S3))


class UrlHelpersTest(unittest.TestCase):
    def test_redacts_database_password(self):
        self.assertEqual(
            "postgresql://user:***@db.example:5432/bdtopo?sslmode=prefer",
            bdtopo._redact_url("postgresql://user:secret@db.example:5432/bdtopo?sslmode=prefer"),
        )

    def test_derives_outscale_region_from_endpoint(self):
        self.assertEqual(
            "cloudgouv-eu-west-1",
            bdtopo._region_from_endpoint("https://oos.cloudgouv-eu-west-1.outscale.com"),
        )
        self.assertIsNone(bdtopo._region_from_endpoint("https://s3.amazonaws.com"))


# --- Pipelines ----------------------------------------------------------------


def _args(**overrides) -> argparse.Namespace:
    defaults = dict(
        skip_download=False,
        skip_import=True,
        keep_archives=False,
        urls=None,
        zones=["FXX", "MTQ"],
        tables=None,
        url=None,
        prod=None,
        overwrite=False,
        yes=True,
        skip_migrate=False,
    )
    defaults.update(overrides)
    return argparse.Namespace(**defaults)


ARCHIVES = [
    {
        "zone": "FXX",
        "name": f"{FXX}_2026-11-29.7z",
        "urls": [f"https://geopf/{FXX}_2026-11-29.7z.001", f"https://geopf/{FXX}_2026-11-29.7z.002"],
    },
    {"zone": "MTQ", "name": f"{MTQ}_2026-11-29.7z", "urls": [f"https://geopf/{MTQ}_2026-11-29.7z"]},
]


def _gpkg_path(zone: str, table: str) -> str:
    return f"{zone}_2026-11-29/1_DONNEES_LIVRAISON_X/BDT_3-5_EXPRESS_GPKG_{zone}_ED2026-11-29/TRANSPORT/{table}.gpkg"


def _fake_download(url, dest_path):
    dest_path.write_bytes(url.encode())


def _fake_list(first_part, table_names, zone):
    return [{"zone": zone, "table": table, "path": _gpkg_path(zone, table), "size": 1} for table in table_names]


def _fake_extract(first_part, dest_dir, paths):
    for path in paths:
        (dest_dir / path).parent.mkdir(parents=True, exist_ok=True)
        (dest_dir / path).write_bytes(b"gpkg")
    return True


class PipelineTestCase(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.download_dir = Path(tmp.name)
        self.archives_dir = self.download_dir / "archives"
        self.extracted_dir = self.download_dir / "extracted"

        for target, kwargs in self.patches():
            patcher = mock.patch.object(bdtopo, target, **kwargs)
            setattr(self, target, patcher.start())
            self.addCleanup(patcher.stop)

    def patches(self) -> list:
        return [
            ("_resolve_archives", {"return_value": ARCHIVES}),
            ("_load_table_names", {"return_value": ["troncon_de_route", "voie_nommee"]}),
            ("_download_file", {"side_effect": _fake_download}),
            ("_list_archive_gpkgs", {"side_effect": _fake_list}),
        ]


class S3PipelineTest(PipelineTestCase):
    S3 = bdtopo.S3Config(bucket="bucket", endpoint="oos.example", region="eu", prefix="bdtopo")

    def patches(self):
        self.s3_cp_calls = []

        def fake_s3_cp(source, destination, s3):
            self.s3_cp_calls.append((source, destination))
            return 0

        return super().patches() + [
            ("_resolve_s3_config", {"return_value": self.S3}),
            ("_extract_7z_entries", {"side_effect": _fake_extract}),
            ("_s3_cp", {"side_effect": fake_s3_cp}),
            ("_write_github_output", {}),
        ]

    def _run(self, **args):
        return bdtopo._run_s3_pipeline(_args(**args), self.download_dir, self.archives_dir, self.extracted_dir)

    def test_uploads_gpkgs_of_every_territory_and_a_manifest(self):
        self.assertEqual(0, self._run())

        self.assertEqual(
            [
                "s3://bucket/bdtopo/FXX/troncon_de_route.gpkg",
                "s3://bucket/bdtopo/FXX/voie_nommee.gpkg",
                "s3://bucket/bdtopo/MTQ/troncon_de_route.gpkg",
                "s3://bucket/bdtopo/MTQ/voie_nommee.gpkg",
                "s3://bucket/bdtopo/manifest.json",
            ],
            [destination for _, destination in self.s3_cp_calls],
        )

        manifest = json.loads((self.download_dir / "bdtopo_manifest.json").read_text())
        self.assertEqual("2026-11-29", manifest["millesime"])
        self.assertEqual(["FXX", "MTQ"], manifest["zones"])
        self.assertEqual(
            [
                ("FXX", "troncon_de_route"),
                ("FXX", "voie_nommee"),
                ("MTQ", "troncon_de_route"),
                ("MTQ", "voie_nommee"),
            ],
            [(e["zone"], e["table"]) for e in manifest["entries"]],
        )
        self._write_github_output.assert_called_once_with("millesime", "2026-11-29")

    def test_extracts_from_first_part_and_deletes_parts(self):
        self._run()

        self.assertEqual(
            [f"{FXX}_2026-11-29.7z.001", f"{MTQ}_2026-11-29.7z"],
            [call.args[0].name for call in self._extract_7z_entries.call_args_list],
        )
        self.assertEqual([], list(self.archives_dir.iterdir()))

    def test_keeps_parts_with_keep_archives(self):
        self._run(keep_archives=True)

        self.assertEqual(3, len(list(self.archives_dir.iterdir())))

    def test_fails_without_manifest_when_an_archive_has_no_target_gpkg(self):
        self._list_archive_gpkgs.side_effect = (
            lambda first_part, tables, zone: [] if zone == "MTQ" else _fake_list(first_part, tables, zone)
        )

        with mock.patch("sys.stderr"):
            self.assertEqual(1, self._run())
        self.assertNotIn("s3://bucket/bdtopo/manifest.json", [d for _, d in self.s3_cp_calls])

    def test_skip_download_without_local_parts_reuses_s3_manifest(self):
        manifest = {
            "millesime": "2026-11-29",
            "entries": [{"zone": "MTQ", "table": "voie_nommee", "path": "x.gpkg", "key": "bdtopo/MTQ/voie_nommee.gpkg"}],
        }

        with mock.patch.object(bdtopo, "_download_manifest_from_s3", return_value=manifest), mock.patch.object(
            bdtopo, "_run_s3_import", return_value=0
        ) as run_import:
            self.assertEqual(0, self._run(skip_download=True))

        self._download_file.assert_not_called()
        self.assertIs(manifest, run_import.call_args.args[1])

    def test_skip_download_reuses_local_parts(self):
        self.archives_dir.mkdir()
        (self.archives_dir / f"{MTQ}_2026-11-29.7z").write_bytes(b"x")

        self.assertEqual(0, self._run(skip_download=True))

        self._download_file.assert_not_called()
        self._resolve_archives.assert_not_called()
        self.assertEqual(["MTQ"], [call.args[2] for call in self._list_archive_gpkgs.call_args_list])


class LocalArchivePipelineTest(PipelineTestCase):
    def _run(self, **args):
        return bdtopo._run_local_archive_pipeline(_args(**args), self.download_dir, self.archives_dir)

    def test_merges_volumes_into_one_archive_per_territory(self):
        self.assertEqual(0, self._run())

        merged = self.archives_dir / f"{FXX}_2026-11-29.7z"
        self.assertEqual(
            f"https://geopf/{FXX}_2026-11-29.7z.001https://geopf/{FXX}_2026-11-29.7z.002".encode(),
            merged.read_bytes(),
        )
        self.assertEqual(
            sorted([f"{FXX}_2026-11-29.7z", f"{MTQ}_2026-11-29.7z", "bdtopo_manifest.json"]),
            sorted(p.name for p in self.archives_dir.iterdir()),
        )

    def test_writes_manifest_referencing_each_archive(self):
        self._run()

        entries = json.loads((self.archives_dir / "bdtopo_manifest.json").read_text())["entries"]
        self.assertEqual(
            {("FXX", f"{FXX}_2026-11-29.7z"), ("MTQ", f"{MTQ}_2026-11-29.7z")},
            {(e["zone"], e["archive"]) for e in entries},
        )

    def test_imports_from_the_archives_directory(self):
        with mock.patch.object(bdtopo, "_run_bdtopo_update", return_value=0) as run_update:
            self.assertEqual(0, self._run(skip_import=False))

        self.assertEqual(
            ["--archive", str(self.archives_dir), "--manifest", str(self.archives_dir / "bdtopo_manifest.json")],
            run_update.call_args.args[1],
        )
        self.assertEqual("2026-11-29", run_update.call_args.kwargs["millesime"])

    def test_skip_download_reuses_merged_archives(self):
        self._run()
        self._download_file.reset_mock()
        self._list_archive_gpkgs.reset_mock()

        self.assertEqual(0, self._run(skip_download=True))

        self._download_file.assert_not_called()
        self.assertEqual(
            [f"{FXX}_2026-11-29.7z", f"{MTQ}_2026-11-29.7z"],
            [call.args[0].name for call in self._list_archive_gpkgs.call_args_list],
        )


class CliTest(unittest.TestCase):
    def _main(self, *argv):
        with mock.patch("sys.argv", ["bdtopo_download_and_update", *argv]), mock.patch.object(
            bdtopo, "_load_project_env"
        ):
            return bdtopo.main()

    def test_rejects_unknown_zone(self):
        with mock.patch("sys.stderr"), self.assertRaises(SystemExit) as ctx:
            self._main("--zones", "XXX")

        self.assertEqual(2, ctx.exception.code)

    def test_downloads_every_territory_by_default(self):
        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(
            bdtopo, "_run_local_archive_pipeline", return_value=0
        ) as pipeline:
            self._main("--local-archive", "--download-dir", tmp)

        self.assertEqual(list(bdtopo.BDTOPO_ZONES), pipeline.call_args.args[0].zones)

    def test_restricts_territories_with_zones_option(self):
        with tempfile.TemporaryDirectory() as tmp, mock.patch.object(bdtopo, "_run_s3_pipeline", return_value=0) as pipeline:
            self._main("--s3", "--zones", "FXX", "MTQ", "--download-dir", tmp)

        self.assertEqual(["FXX", "MTQ"], pipeline.call_args.args[0].zones)


if __name__ == "__main__":
    unittest.main()
