// swift-tools-version:5.9
// Platformdan bağımsız çekirdek mantık (API modelleri, parça planı, biçimlendirme, sıralama, çevrimdışı dizin)
// ve testleri:  cd ios && swift test
// Yalnız Foundation kullanır; Linux'ta da derlenir ve test edilir.
import PackageDescription

let package = Package(
    name: "OwnFilesCore",
    platforms: [.iOS(.v17), .macOS(.v14)],
    products: [.library(name: "OwnFilesCore", targets: ["OwnFilesCore"])],
    targets: [
        .target(name: "OwnFilesCore", path: "Core/Sources/OwnFilesCore"),
        .testTarget(name: "OwnFilesCoreTests", dependencies: ["OwnFilesCore"], path: "Core/Tests/OwnFilesCoreTests"),
    ]
)
