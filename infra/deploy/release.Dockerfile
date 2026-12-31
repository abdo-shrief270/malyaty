# The release bundle: the few files a server needs for one version. They travel as an image, never over SSH.
# tools/release/build-release.sh gives it a folder that holds exactly these files.
FROM scratch
COPY . /release/
