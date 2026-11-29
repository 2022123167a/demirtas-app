import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  FlatList,
  KeyboardAvoidingView,
  Platform,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { StatusBar } from 'expo-status-bar';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';

// Canlı Railway HTTPS API adresi
const DEFAULT_API_URL = 'https://demirtas-app-production.up.railway.app/api/sync.php';

const LEGACY_API_URLS = [
  'http://192.168.1.101:8000/api/sync.php',
  'http://192.168.1.101/demirtas-erp/api/sync.php',
  'http://10.0.2.2/demirtas-erp/api/sync.php',
  'http://localhost:8000/api/sync.php',
  'http://localhost/demirtas-erp/api/sync.php',
];

function isLocalLegacyUrl(url) {
  const trimmed = String(url || '').trim();
  if (!trimmed) return true;
  if (LEGACY_API_URLS.includes(trimmed)) return true;
  return /^http:\/\/(192\.168\.|10\.0\.2\.2|127\.0\.0\.1|localhost)/i.test(trimmed);
}

const STORAGE_KEYS = {
  AUTH: '@demirtas_auth',
  ACCOUNTS: '@demirtas_accounts',
  PRODUCTS: '@demirtas_products',
  PENDING_ORDERS: '@demirtas_pending_orders',
  API_URL: '@demirtas_api_url',
};

function safeJsonParse(raw, fallback) {
  if (!raw) return fallback;
  try {
    const parsed = JSON.parse(raw);
    return parsed ?? fallback;
  } catch {
    return fallback;
  }
}

/**
 * Çevrimdışı siparişler için benzersiz UUID v4 üretir (idempotency anahtarı).
 */
function generateUuidV4() {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

function MainApp() {
  const [apiUrl, setApiUrl] = useState(DEFAULT_API_URL);
  const [auth, setAuth] = useState(null); // { token, user }
  const [username, setUsername] = useState('satisci');
  const [password, setPassword] = useState('');
  const [loading, setLoading] = useState(false);

  const [accounts, setAccounts] = useState([]);
  const [products, setProducts] = useState([]);
  const [pendingOrders, setPendingOrders] = useState([]);

  const [activeTab, setActiveTab] = useState('order'); // 'order' | 'queue'
  const [customerQuery, setCustomerQuery] = useState('');
  const [productQuery, setProductQuery] = useState('');
  const [selectedCustomer, setSelectedCustomer] = useState(null);
  const [cart, setCart] = useState([]); // [{ product, quantity }]
  const [orderNote, setOrderNote] = useState('');

  // Başlangıçta yerel önbelleği yükle
  useEffect(() => {
    (async () => {
      try {
        const [savedUrl, savedAuth, savedAcc, savedProd, savedQueue] = await Promise.all([
          AsyncStorage.getItem(STORAGE_KEYS.API_URL),
          AsyncStorage.getItem(STORAGE_KEYS.AUTH),
          AsyncStorage.getItem(STORAGE_KEYS.ACCOUNTS),
          AsyncStorage.getItem(STORAGE_KEYS.PRODUCTS),
          AsyncStorage.getItem(STORAGE_KEYS.PENDING_ORDERS),
        ]);
        if (savedUrl && !isLocalLegacyUrl(savedUrl)) {
          setApiUrl(savedUrl.trim());
        } else {
          await AsyncStorage.setItem(STORAGE_KEYS.API_URL, DEFAULT_API_URL);
        }
        const parsedAuth = safeJsonParse(savedAuth, null);
        if (parsedAuth && parsedAuth.token && parsedAuth.user) setAuth(parsedAuth);
        const parsedAcc = safeJsonParse(savedAcc, []);
        if (Array.isArray(parsedAcc)) setAccounts(parsedAcc);
        const parsedProd = safeJsonParse(savedProd, []);
        if (Array.isArray(parsedProd)) setProducts(parsedProd);
        const parsedQueue = safeJsonParse(savedQueue, []);
        if (Array.isArray(parsedQueue)) setPendingOrders(parsedQueue);
      } catch (e) {
        console.warn('Önbellek okuma hatası:', e);
      }
    })();
  }, []);

  const handleLogin = async () => {
    if (!username.trim() || !password) {
      Alert.alert('Uyarı', 'Lütfen kullanıcı adı ve şifre girin.');
      return;
    }
    setLoading(true);
    try {
      await AsyncStorage.setItem(STORAGE_KEYS.API_URL, apiUrl.trim());
      const res = await fetch(`${apiUrl.trim()}?action=login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ username: username.trim(), password }),
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        Alert.alert('Giriş Hatası', json.message || 'Giriş başarısız.');
        return;
      }
      const nextAuth = { token: json.token, user: json.user };
      setAuth(nextAuth);
      await AsyncStorage.setItem(STORAGE_KEYS.AUTH, JSON.stringify(nextAuth));
      await fetchBootstrap(nextAuth.token, apiUrl.trim());
    } catch (err) {
      Alert.alert('Bağlantı Hatası', 'Sunucuya ulaşılamadı. API adresini ve internet bağlantınızı kontrol edin.');
    } finally {
      setLoading(false);
    }
  };

  const handleLogout = async () => {
    setAuth(null);
    await AsyncStorage.removeItem(STORAGE_KEYS.AUTH);
  };

  const fetchBootstrap = async (tokenOverride = null, urlOverride = null) => {
    const token = tokenOverride || auth?.token;
    const base = urlOverride || apiUrl;
    if (!token) return;
    setLoading(true);
    try {
      const res = await fetch(`${base}?action=bootstrap`, {
        headers: { Authorization: `Bearer ${token}` },
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        Alert.alert('Hata', json.message || 'Veriler güncellenemedi.');
        return;
      }
      setAccounts(json.accounts || []);
      setProducts(json.products || []);
      await Promise.all([
        AsyncStorage.setItem(STORAGE_KEYS.ACCOUNTS, JSON.stringify(json.accounts || [])),
        AsyncStorage.setItem(STORAGE_KEYS.PRODUCTS, JSON.stringify(json.products || [])),
      ]);
      Alert.alert('Güncellendi', `${(json.accounts || []).length} cari ve ${(json.products || []).length} ürün indirildi.`);
    } catch (e) {
      Alert.alert('Çevrimdışı Mod', 'Sunucuya erişilemedi; cihazdaki önbellek verileri kullanılıyor.');
    } finally {
      setLoading(false);
    }
  };

  const addToCart = (product) => {
    setCart((prev) => {
      const idx = prev.findIndex((x) => x.product.id === product.id);
      if (idx >= 0) {
        const updated = [...prev];
        updated[idx] = { ...updated[idx], quantity: updated[idx].quantity + 1 };
        return updated;
      }
      return [...prev, { product, quantity: 1 }];
    });
  };

  const updateCartQty = (productId, delta) => {
    setCart((prev) =>
      prev
        .map((item) =>
          item.product.id === productId
            ? { ...item, quantity: Math.max(0, item.quantity + delta) }
            : item
        )
        .filter((item) => item.quantity > 0)
    );
  };

  const cartTotal = cart.reduce((sum, item) => {
    const price = Number(item.product?.sale_price || 0);
    const vatRate = Number(item.product?.vat_rate || 0);
    const net = item.quantity * price;
    const vat = net * (vatRate / 100);
    return sum + net + vat;
  }, 0);

  // Çevrimdışı siparişi AsyncStorage kuyruğuna kaydet
  const saveOrderOffline = async () => {
    if (!selectedCustomer) {
      Alert.alert('Eksik Bilgi', 'Lütfen önce bir müşteri seçin.');
      return;
    }
    if (cart.length === 0) {
      Alert.alert('Eksik Bilgi', 'Lütfen sepete en az bir ürün ekleyin.');
      return;
    }

    const newOrder = {
      client_uuid: generateUuidV4(),
      customer_id: selectedCustomer.id,
      customer_name: selectedCustomer.name,
      created_at: new Date().toISOString(),
      notes: orderNote.trim(),
      estimated_total: Number(cartTotal.toFixed(2)),
      currency: selectedCustomer.currency || 'TRY',
      items: cart.map((c) => ({
        product_id: c.product.id,
        product_name: c.product.name,
        unit_used: c.product.sale_unit,
        quantity: c.quantity,
        unit_price: c.product.sale_price,
        discount_rate: 0,
      })),
    };

    const nextQueue = [newOrder, ...pendingOrders];
    setPendingOrders(nextQueue);
    await AsyncStorage.setItem(STORAGE_KEYS.PENDING_ORDERS, JSON.stringify(nextQueue));

    setCart([]);
    setOrderNote('');
    Alert.alert(
      'Çevrimdışı Kaydedildi',
      `Sipariş cihaz hafızasına kaydedildi (UUID: ${newOrder.client_uuid.slice(0, 8)}...). İnternet olduğunda "Senkronize Et" ile merkeze gönderebilirsiniz.`
    );
  };

  // Bekleyen çevrimdışı siparişleri api/sync.php'ye gönder
  const syncPendingOrders = async () => {
    if (pendingOrders.length === 0) {
      Alert.alert('Bilgi', 'Senkronize edilecek bekleyen sipariş bulunmuyor.');
      return;
    }
    setLoading(true);
    try {
      const res = await fetch(apiUrl.trim(), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Authorization: `Bearer ${auth.token}`,
        },
        body: JSON.stringify({ orders: pendingOrders }),
      });
      const json = await res.json();
      if (!res.ok || !json.success) {
        Alert.alert('Hata', json.message || 'Senkronizasyon başarısız.');
        return;
      }

      const syncedUuids = new Set(
        (json.results || [])
          .filter((r) => r.status === 'synced' || r.status === 'already_synced')
          .map((r) => r.client_uuid)
      );

      const remaining = pendingOrders.filter((o) => !syncedUuids.has(o.client_uuid));
      setPendingOrders(remaining);
      await AsyncStorage.setItem(STORAGE_KEYS.PENDING_ORDERS, JSON.stringify(remaining));

      const summary = (json.results || [])
        .map((r) => `• ${r.order_no || r.client_uuid.slice(0, 8)}: ${r.message}`)
        .join('\n');
      Alert.alert('Senkronizasyon Tamamlandı', summary || 'İşlem tamamlandı.');
    } catch (e) {
      Alert.alert('Bağlantı Yok', 'İnternet bağlantısı kurulamadı. Siparişler cihazda güvenle saklanmaya devam ediyor.');
    } finally {
      setLoading(false);
    }
  };

  // =========================================================================
  // GİRİŞ EKRANI
  // =========================================================================
  if (!auth) {
    return (
      <SafeAreaView style={styles.container} edges={['top', 'bottom']}>
        <StatusBar style="dark" />
        <KeyboardAvoidingView
          style={styles.loginBox}
          behavior={Platform.OS === 'ios' ? 'padding' : undefined}
        >
          <Text style={styles.brandTitle}>Demirtaş Saha Satış</Text>
          <Text style={styles.brandSub}>Çevrimdışı Destekli Mobil Sipariş Uygulaması</Text>

          <Text style={styles.label}>Sunucu API Adresi</Text>
          <TextInput
            style={styles.input}
            value={apiUrl}
            onChangeText={setApiUrl}
            autoCapitalize="none"
            autoCorrect={false}
            keyboardType="url"
            placeholder="https://demirtas-app-production.up.railway.app/api/sync.php"
          />

          <Text style={styles.label}>Kullanıcı Adı</Text>
          <TextInput
            style={styles.input}
            value={username}
            onChangeText={setUsername}
            autoCapitalize="none"
            autoCorrect={false}
            placeholder="Örn: satisci"
          />

          <Text style={styles.label}>Şifre</Text>
          <TextInput
            style={styles.input}
            value={password}
            onChangeText={setPassword}
            secureTextEntry
            placeholder="••••••"
          />

          <TouchableOpacity style={styles.primaryBtn} onPress={handleLogin} disabled={loading}>
            {loading ? <ActivityIndicator color="#fff" /> : <Text style={styles.btnText}>Giriş Yap</Text>}
          </TouchableOpacity>
        </KeyboardAvoidingView>
      </SafeAreaView>
    );
  }

  const filteredCustomers = accounts
    .filter(
      (a) =>
        (a.name || '').toLowerCase().includes(customerQuery.toLowerCase()) ||
        (a.code || '').toLowerCase().includes(customerQuery.toLowerCase())
    )
    .slice(0, 12);

  const filteredProducts = products
    .filter(
      (p) =>
        (p.name || '').toLowerCase().includes(productQuery.toLowerCase()) ||
        (p.sku || '').toLowerCase().includes(productQuery.toLowerCase())
    )
    .slice(0, 20);

  return (
    <SafeAreaView style={styles.container} edges={['top', 'bottom']}>
      <StatusBar style="light" />
      {/* Üst Başlık */}
      <View style={styles.header}>
        <View>
          <Text style={styles.headerTitle}>Demirtaş Saha Satış</Text>
          <Text style={styles.headerSub}>
            {auth.user?.full_name || 'Kullanıcı'} ({auth.user?.role || '-'})
          </Text>
        </View>
        <View style={{ flexDirection: 'row', gap: 8 }}>
          <TouchableOpacity style={styles.headerBtn} onPress={() => fetchBootstrap()}>
            <Text style={styles.headerBtnText}>Veri Çek</Text>
          </TouchableOpacity>
          <TouchableOpacity style={[styles.headerBtn, { backgroundColor: '#dc3545' }]} onPress={handleLogout}>
            <Text style={styles.headerBtnText}>Çıkış</Text>
          </TouchableOpacity>
        </View>
      </View>

      {/* Sekmeler */}
      <View style={styles.tabBar}>
        <TouchableOpacity
          style={[styles.tabItem, activeTab === 'order' && styles.tabActive]}
          onPress={() => setActiveTab('order')}
        >
          <Text style={[styles.tabText, activeTab === 'order' && styles.tabTextActive]}>Yeni Sipariş</Text>
        </TouchableOpacity>
        <TouchableOpacity
          style={[styles.tabItem, activeTab === 'queue' && styles.tabActive]}
          onPress={() => setActiveTab('queue')}
        >
          <Text style={[styles.tabText, activeTab === 'queue' && styles.tabTextActive]}>
            Bekleyenler ({pendingOrders.length})
          </Text>
        </TouchableOpacity>
      </View>

      {activeTab === 'order' ? (
        <ScrollView style={styles.content}>
          {/* 1. Müşteri Seçimi */}
          <Text style={styles.sectionTitle}>1. Müşteri Seçimi</Text>
          {selectedCustomer ? (
            <View style={styles.card}>
              <Text style={styles.cardTitle}>{selectedCustomer.name}</Text>
              <Text style={styles.cardSub}>
                Bakiye: {Number(selectedCustomer.current_balance || 0).toLocaleString('tr-TR')}{' '}
                {selectedCustomer.currency || 'TRY'}
                {selectedCustomer.risk_limit !== null && selectedCustomer.risk_limit !== undefined
                  ? ` | Limit: ${Number(selectedCustomer.risk_limit).toLocaleString('tr-TR')} ${selectedCustomer.currency || 'TRY'}`
                  : ' | Limitsiz'}
              </Text>
              {Number(selectedCustomer.is_credit_blocked) === 1 && (
                <Text style={styles.dangerText}>UYARI: Hesap Blokeli (Sipariş Patron Onayına Düşer)</Text>
              )}
              <TouchableOpacity onPress={() => setSelectedCustomer(null)}>
                <Text style={styles.linkText}>Müşteriyi Değiştir</Text>
              </TouchableOpacity>
            </View>
          ) : (
            <View>
              <TextInput
                style={styles.input}
                value={customerQuery}
                onChangeText={setCustomerQuery}
                placeholder="Müşteri adı veya kodu ara..."
              />
              {filteredCustomers.map((c) => (
                <TouchableOpacity key={c.id} style={styles.listItem} onPress={() => setSelectedCustomer(c)}>
                  <Text style={styles.listTitle}>{c.name}</Text>
                  <Text style={styles.listSub}>
                    {c.code} • Bakiye: {Number(c.current_balance || 0).toLocaleString('tr-TR')} {c.currency || 'TRY'}
                    {Number(c.is_credit_blocked) === 1 ? ' • BLOKELİ' : ''}
                  </Text>
                </TouchableOpacity>
              ))}
            </View>
          )}

          {/* 2. Ürün Seçimi ve Sepet */}
          <Text style={[styles.sectionTitle, { marginTop: 16 }]}>2. Ürün Ekle</Text>
          <TextInput
            style={styles.input}
            value={productQuery}
            onChangeText={setProductQuery}
            placeholder="Stok kodu veya ürün adı ara..."
          />
          {filteredProducts.map((p) => (
            <View key={p.id} style={styles.productRow}>
              <View style={{ flex: 1 }}>
                <Text style={styles.listTitle}>{p.name}</Text>
                <Text style={styles.listSub}>
                  {p.sku} • {Number(p.sale_price || 0).toLocaleString('tr-TR')} ₺ / {p.sale_unit} (Stok: {p.total_qty ?? 0})
                </Text>
              </View>
              <TouchableOpacity style={styles.addBtn} onPress={() => addToCart(p)}>
                <Text style={styles.btnText}>+ Ekle</Text>
              </TouchableOpacity>
            </View>
          ))}

          {/* 3. Sepet Özeti */}
          {cart.length > 0 && (
            <View style={[styles.card, { marginTop: 16, marginBottom: 30 }]}>
              <Text style={styles.sectionTitle}>Sepet ({cart.length} Kalem)</Text>
              {cart.map((item) => (
                <View key={item.product.id} style={styles.cartRow}>
                  <Text style={{ flex: 1, fontSize: 13 }}>{item.product.name}</Text>
                  <TouchableOpacity style={styles.qtyBtn} onPress={() => updateCartQty(item.product.id, -1)}>
                    <Text>-</Text>
                  </TouchableOpacity>
                  <Text style={{ marginHorizontal: 8, fontWeight: 'bold' }}>{item.quantity}</Text>
                  <TouchableOpacity style={styles.qtyBtn} onPress={() => updateCartQty(item.product.id, 1)}>
                    <Text>+</Text>
                  </TouchableOpacity>
                </View>
              ))}
              <TextInput
                style={[styles.input, { marginTop: 10 }]}
                value={orderNote}
                onChangeText={setOrderNote}
                placeholder="Sipariş / Şantiye Notu..."
              />
              <Text style={styles.totalText}>
                Tahmini Toplam (KDV Dahil): {cartTotal.toLocaleString('tr-TR', { minimumFractionDigits: 2 })} ₺
              </Text>
              <TouchableOpacity style={styles.successBtn} onPress={saveOrderOffline}>
                <Text style={styles.btnText}>Çevrimdışı Siparişi Kaydet</Text>
              </TouchableOpacity>
            </View>
          )}
        </ScrollView>
      ) : (
        <View style={styles.content}>
          <TouchableOpacity style={styles.primaryBtn} onPress={syncPendingOrders} disabled={loading}>
            {loading ? (
              <ActivityIndicator color="#fff" />
            ) : (
              <Text style={styles.btnText}>Bekleyen Siparişleri Senkronize Et ({pendingOrders.length})</Text>
            )}
          </TouchableOpacity>

          <FlatList
            data={pendingOrders}
            keyExtractor={(item) => item.client_uuid}
            style={{ marginTop: 12 }}
            ListEmptyComponent={<Text style={styles.emptyText}>Bekleyen çevrimdışı sipariş yok.</Text>}
            renderItem={({ item }) => (
              <View style={styles.card}>
                <Text style={styles.cardTitle}>{item.customer_name}</Text>
                <Text style={styles.cardSub}>
                  UUID: {(item.client_uuid || '').slice(0, 13)}... • {(item.items || []).length} Kalem •{' '}
                  {Number(item.estimated_total || 0).toLocaleString('tr-TR')} {item.currency || 'TRY'}
                </Text>
                <Text style={styles.listSub}>Tarih: {new Date(item.created_at).toLocaleString('tr-TR')}</Text>
              </View>
            )}
          />
        </View>
      )}
    </SafeAreaView>
  );
}

export default function App() {
  return (
    <SafeAreaProvider>
      <MainApp />
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: '#f4f6fb' },
  loginBox: { flex: 1, justifyContent: 'center', padding: 24 },
  brandTitle: { fontSize: 26, fontWeight: 'bold', color: '#1a3c6e', textAlign: 'center' },
  brandSub: { fontSize: 13, color: '#666', textAlign: 'center', marginBottom: 24 },
  header: { backgroundColor: '#1a3c6e', padding: 14, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  headerTitle: { color: '#fff', fontSize: 17, fontWeight: 'bold' },
  headerSub: { color: '#dbeafe', fontSize: 12 },
  headerBtn: { backgroundColor: '#2563a8', paddingHorizontal: 10, paddingVertical: 6, borderRadius: 6 },
  headerBtnText: { color: '#fff', fontSize: 12, fontWeight: '600' },
  tabBar: { flexDirection: 'row', backgroundColor: '#fff', borderBottomWidth: 1, borderColor: '#e5e7eb' },
  tabItem: { flex: 1, paddingVertical: 12, alignItems: 'center' },
  tabActive: { borderBottomWidth: 3, borderColor: '#1a3c6e' },
  tabText: { color: '#6b7280', fontWeight: '600' },
  tabTextActive: { color: '#1a3c6e' },
  content: { flex: 1, padding: 14 },
  sectionTitle: { fontSize: 15, fontWeight: 'bold', color: '#1a3c6e', marginBottom: 8 },
  label: { fontSize: 12, fontWeight: '600', color: '#374151', marginBottom: 4 },
  input: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#d1d5db', borderRadius: 8, padding: 10, marginBottom: 10 },
  primaryBtn: { backgroundColor: '#1a3c6e', padding: 14, borderRadius: 8, alignItems: 'center' },
  successBtn: { backgroundColor: '#198754', padding: 14, borderRadius: 8, alignItems: 'center', marginTop: 10 },
  addBtn: { backgroundColor: '#2563a8', paddingHorizontal: 12, paddingVertical: 8, borderRadius: 6 },
  btnText: { color: '#fff', fontWeight: 'bold', fontSize: 14 },
  card: { backgroundColor: '#fff', padding: 12, borderRadius: 8, marginBottom: 10, borderWidth: 1, borderColor: '#e5e7eb' },
  cardTitle: { fontSize: 15, fontWeight: 'bold', color: '#111827' },
  cardSub: { fontSize: 13, color: '#4b5563', marginTop: 4 },
  dangerText: { color: '#dc3545', fontWeight: 'bold', fontSize: 12, marginTop: 4 },
  linkText: { color: '#2563a8', fontWeight: '600', marginTop: 6 },
  listItem: { backgroundColor: '#fff', padding: 10, borderRadius: 6, marginBottom: 6, borderWidth: 1, borderColor: '#e5e7eb' },
  productRow: { backgroundColor: '#fff', padding: 10, borderRadius: 6, marginBottom: 6, borderWidth: 1, borderColor: '#e5e7eb', flexDirection: 'row', alignItems: 'center' },
  listTitle: { fontSize: 14, fontWeight: '600', color: '#111827' },
  listSub: { fontSize: 12, color: '#6b7280', marginTop: 2 },
  cartRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 6, borderBottomWidth: 1, borderColor: '#f3f4f6' },
  qtyBtn: { borderWidth: 1, borderColor: '#d1d5db', width: 28, height: 28, alignItems: 'center', justifyContent: 'center', borderRadius: 4 },
  totalText: { fontSize: 15, fontWeight: 'bold', color: '#1a3c6e', marginTop: 10, textAlign: 'right' },
  emptyText: { textAlign: 'center', color: '#6b7280', marginTop: 40 },
});
