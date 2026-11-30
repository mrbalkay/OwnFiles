import Foundation

/// Cihazdaki yerel veri (yükleme kuyruğu, çevrimdışı kopyalar, önizleme önbelleği, paylaşım gelen kutusu)
/// tek bir hesaba aittir. Başka bir hesap giriş yaptığında bu veri yeni hesabın jetonuyla kullanılmamalıdır.
enum AccountGuard {
    /// Giriş yapan kullanıcı yerel verinin sahibi değilse veri silinmelidir.
    /// Sahibi bilinmeyen (eski sürümden kalan) veri de güvenli tarafta kalmak için silinir.
    static func mustWipe(previousOwner: Int?, newUser: Int, hasLocalData: Bool) -> Bool {
        guard let previousOwner else { return hasLocalData }
        return previousOwner != newUser
    }
}

/// Taşı / kopyala hedef seçicisinin açılacağı yer.
enum FolderPickerStart {
    /// Sahibi olunan düğüm için kendi kökümüz ([]). Paylaşılan ağaçtaki düğüm için ağacın kökünden düğümün
    /// üst klasörüne kadar olan zincir (GET nodes/{id} `path`'i, sunucuda paylaşılan köke kırpılmıştır).
    /// Doğrudan paylaşılmış düğümün içinde bulunabileceği bir ağaç yoktur ([]).
    static func stack(for node: Node, path: [PathItem]) -> [PathItem] {
        guard !node.isOwner else { return [] }
        var chain = path
        if chain.last?.id == node.id { chain.removeLast() }
        return chain
    }
}
