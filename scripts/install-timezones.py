#!/usr/bin/env python3
"""Build a local polygon index from a Timezone Boundary Builder GeoJSON ZIP."""
import argparse
import json
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZipFile


def bounds(ring):
    xs, ys = zip(*ring)
    return [min(xs), min(ys), max(xs), max(ys)]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    args = parser.parse_args()
    destination = Path(__file__).resolve().parents[1] / "storage/app/timezones"
    if destination.exists():
        parser.error(f"{destination} already exists. Move it aside before installing another version.")

    with ZipFile(args.archive) as archive:
        name = next((name for name in archive.namelist() if Path(name).name == "combined.json"), None)
        if name is None:
            parser.error("The ZIP must contain combined.json.")
        with archive.open(name) as source:
            features = json.load(source)["features"]

    with TemporaryDirectory(dir=destination.parent) as scratch:
        staging = Path(scratch) / "dataset"
        staging.mkdir()
        index = []
        for feature in features:
            zone = feature["properties"]["tzid"]
            geometry = feature["geometry"]
            if geometry["type"] == "Polygon":
                polygons = [geometry["coordinates"]]
            elif geometry["type"] == "MultiPolygon":
                polygons = geometry["coordinates"]
            else:
                raise ValueError(f"Unsupported geometry: {geometry['type']}")
            polygon_bounds = [bounds(polygon[0]) for polygon in polygons]
            extent = [
                min(box[0] for box in polygon_bounds), min(box[1] for box in polygon_bounds),
                max(box[2] for box in polygon_bounds), max(box[3] for box in polygon_bounds),
            ]
            filename = f"{len(index)}.json"
            (staging / filename).write_text(json.dumps([
                [box, polygon] for box, polygon in zip(polygon_bounds, polygons)
            ], separators=(",", ":")), encoding="utf-8")
            index.append([zone, filename, extent])
        if not index:
            raise ValueError("The archive contained no time-zone polygons.")
        (staging / "index.json").write_text(json.dumps(index), encoding="utf-8")
        staging.rename(destination)
    print(f"Installed {len(index)} time-zone features in {destination}")


if __name__ == "__main__":
    main()
