#!/bin/sh
# Builds build/assinafy-<version>.tar.gz from the committed HEAD with one top-level assinafy/ directory.
# When the App Store key and certificate exist, the code is signed (appinfo/signature.json) inside a
# throwaway Nextcloud container and the archive signature for the release upload is written to <archive>.sig.
set -eu

app=assinafy
version="$(git show HEAD:appinfo/info.xml | sed -n 's:.*<version>\([^<]*\)</version>.*:\1:p')"
if [ -z "$version" ]; then
	echo "appinfo/info.xml has no version" >&2
	exit 1
fi
key="${ASSINAFY_SIGNING_KEY:-$HOME/.nextcloud/certificates/$app.key}"
certificate="${ASSINAFY_SIGNING_CERTIFICATE:-$HOME/.nextcloud/certificates/$app.crt}"
archive="build/$app-$version.tar.gz"
signing_image="${ASSINAFY_SIGNING_IMAGE:-nextcloud:31-apache@sha256:07ec73cc816e58d6f45a162cd53ef886462c29271a23fc68d0124cec276e3767}"
scratch=

cleanup() {
	if [ -n "$scratch" ]; then
		rm -rf "$scratch"
	fi
	rm -f "build/$app-$version.tar"
}
trap cleanup EXIT HUP INT TERM

mkdir -p build
rm -f "$archive" "$archive.sig"
git archive --format=tar --prefix="$app/" --output="build/$app-$version.tar" HEAD

if [ ! -f "$key" ] || [ ! -f "$certificate" ]; then
	gzip -f "build/$app-$version.tar"
	echo "$archive"
	echo "UNSIGNED: $certificate or $key is missing; the App Store rejects unsigned releases." >&2
	exit 0
fi

image_digest="${signing_image##*@sha256:}"
case "$signing_image" in
	*@sha256:*) ;;
	*) echo "Signing image must be pinned by SHA-256 digest." >&2; exit 1 ;;
esac
case "$image_digest" in
	''|*[!0-9a-f]*) echo "Signing image has an invalid SHA-256 digest." >&2; exit 1 ;;
esac
if [ "${#image_digest}" -ne 64 ]; then
	echo "Signing image has an invalid SHA-256 digest." >&2
	exit 1
fi

scratch="$(mktemp -d "${TMPDIR:-/tmp}/assinafy-sign.XXXXXX")"

docker run --rm \
	--network none \
	--tmpfs /tmp:rw,nosuid,nodev,size=256m \
	-v "$PWD/build/$app-$version.tar:/input/app.tar:ro" \
	-v "$scratch:/output" \
	-v "$key:/keys/app.key:ro" \
	-v "$certificate:/keys/app.crt:ro" \
	-e APP="$app" \
	--entrypoint sh "$signing_image" -c '
		set -eu
		mkdir -p /tmp/keys /tmp/stage
		install -o www-data -m 600 /keys/app.key /tmp/keys/app.key
		install -o www-data -m 644 /keys/app.crt /tmp/keys/app.crt
		tar -xf /input/app.tar -C /tmp/stage
		chown -R www-data /usr/src/nextcloud /tmp/stage
		su -s /bin/sh www-data -c "php /usr/src/nextcloud/occ integrity:sign-app --path=/tmp/stage/$APP --privateKey=/tmp/keys/app.key --certificate=/tmp/keys/app.crt"
		install -m 644 "/tmp/stage/$APP/appinfo/signature.json" /output/signature.json
	'

signature="$scratch/signature.json"
if [ ! -s "$signature" ] || [ "$(wc -c < "$signature")" -gt 1048576 ]; then
	echo "Nextcloud produced an invalid app signature file." >&2
	exit 1
fi
php -r '
	$contents = file_get_contents($argv[1]);
	$data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
	$keys = array_keys($data);
	sort($keys);
	$normalize = static fn (string $value): string => str_replace("\r\n", "\n", trim($value));
	if ($keys !== ["certificate", "hashes", "signature"]
		|| !is_array($data["hashes"] ?? null)
		|| $data["hashes"] === []
		|| !is_string($data["certificate"] ?? null)
		|| !is_string($data["signature"] ?? null)
		|| !hash_equals($normalize(file_get_contents($argv[2])), $normalize($data["certificate"]))
		|| str_contains($contents, "PRIVATE KEY")) {
		exit(1);
	}
' "$signature" "$certificate"
mkdir -p "$scratch/$app/appinfo"
install -m 644 "$signature" "$scratch/$app/appinfo/signature.json"
if tar -tf "build/$app-$version.tar" | grep -qx "$app/appinfo/signature.json"; then
	echo "The committed archive already contains appinfo/signature.json." >&2
	exit 1
fi
# Exclude both the unsigned AppleDouble file and macOS extended attributes.
COPYFILE_DISABLE=1 tar --no-xattrs -rf "build/$app-$version.tar" -C "$scratch" "$app/appinfo/signature.json"
gzip -f "build/$app-$version.tar"
rm -f "build/$app-$version.tar"
openssl dgst -sha512 -sign "$key" "$archive" | openssl base64 > "$archive.sig"
echo "$archive"
echo "Release signature: $archive.sig"
